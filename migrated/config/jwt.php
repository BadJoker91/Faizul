<?php

declare(strict_types=1);

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

/**
 * JWT (HS256) issue / verify helpers for the MedCare CRM session token.
 *
 * Signing and verification use the Composer package firebase/php-jwt ^7.0 (see composer.json).
 * 6.x and older are blocked by Composer: advisory PKSA-y2cr-5h3j-g3ys / CVE-2025-45769
 * (weak HMAC keys accepted), fixed in 7.0.0. v7 refuses an HS256 key shorter than 32 bytes,
 * the same minimum JWT_MIN_SECRET_LEN already enforces.
 * Install it once with `composer install`; this file loads vendor/autoload.php itself, so
 * the pages under public/ need no change.
 *
 * Settings (migrated/.env, loaded by config/config.php; real env vars win):
 *   JWT_SECRET  HMAC-SHA256 key. At least 32 bytes. Never printed or logged.
 *   JWT_EXP     Token lifetime in seconds (default 300). The cookie expires with it.
 *
 * Token transport:
 *   - Browser pages: HttpOnly cookie JWT_COOKIE_NAME (SameSite=Lax, Secure on HTTPS),
 *     so page JavaScript cannot read it.
 *   - API clients: "Authorization: Bearer <token>" is also accepted.
 *
 * Claims: iss, aud, iat, nbf, exp, jti, sub (user id), tid (tenant id), role.
 * No names, usernames or other PII are put in the token: a JWT payload is only
 * base64url-encoded, not encrypted (CLAUDE.md rule 2).
 *
 * Verification (JWT::decode with a Key pinned to HS256) rejects any other alg (including
 * "none"), a bad signature, malformed tokens, nbf / iat in the future and exp in the past.
 * This file then also rejects a wrong iss / aud, a non-positive sub / tid, and a token
 * missing any of exp / nbf / iat / jti.
 *
 * Public API:
 *   jwt_issue_for_user(int $userId, int $tenantId, string $role): array{token: string, expires: int}
 *   jwt_verify(string $token): ?array            claims, or null when invalid / expired
 *   jwt_token_from_request(): ?string            cookie first, then Bearer header
 *   jwt_bearer_token_from_request(): ?string     Bearer header only (API gateway)
 *   jwt_set_cookie(string $token, int $expires): void
 *   jwt_clear_cookie(): void
 */

require_once __DIR__ . '/config.php';

$jwtAutoload = __DIR__ . '/../vendor/autoload.php';
if (is_file($jwtAutoload)) {
    require_once $jwtAutoload;
}
unset($jwtAutoload);

const JWT_ALGORITHM       = 'HS256';
const JWT_ISSUER          = 'medcare-crm';
const JWT_AUDIENCE        = 'medcare-crm';
const JWT_COOKIE_NAME     = 'medcare_token';
const JWT_DEFAULT_TTL     = 300;
const JWT_MIN_SECRET_LEN  = 32;
const JWT_MAX_TOKEN_LEN   = 4096;
const JWT_CLOCK_LEEWAY    = 5; // seconds tolerated on nbf / iat / exp for clock skew

/**
 * @throws RuntimeException when firebase/php-jwt is not installed (run `composer install`).
 */
function jwt_require_library(): void
{
    if (!class_exists(JWT::class) || !class_exists(Key::class)) {
        throw new RuntimeException('firebase/php-jwt is not installed: run `composer install` in migrated/.');
    }
}

/**
 * The HMAC key from JWT_SECRET.
 *
 * @throws RuntimeException when it is missing or shorter than JWT_MIN_SECRET_LEN.
 */
function jwt_secret(): string
{
    $secret = config_env('JWT_SECRET');

    if (strlen($secret) < JWT_MIN_SECRET_LEN) {
        // Name the setting only, never its value.
        throw new RuntimeException('JWT_SECRET is missing or shorter than ' . JWT_MIN_SECRET_LEN . ' bytes.');
    }

    return $secret;
}

/**
 * Token lifetime in seconds from JWT_EXP (positive integer), else JWT_DEFAULT_TTL.
 */
function jwt_ttl(): int
{
    $ttl = filter_var(config_env('JWT_EXP', (string) JWT_DEFAULT_TTL), FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1],
    ]);

    return $ttl === false ? JWT_DEFAULT_TTL : $ttl;
}

/**
 * Issue a token for an authenticated user.
 *
 * @return array{token: string, expires: int}
 * @throws RuntimeException when the library is missing or JWT_SECRET is invalid.
 */
function jwt_issue_for_user(int $userId, int $tenantId, string $role): array
{
    if ($userId <= 0 || $tenantId <= 0) {
        throw new InvalidArgumentException('A token needs a positive user id and tenant id.');
    }

    jwt_require_library();

    $now     = time();
    $expires = $now + jwt_ttl();

    $token = JWT::encode([
        'iss'  => JWT_ISSUER,
        'aud'  => JWT_AUDIENCE,
        'iat'  => $now,
        'nbf'  => $now,
        'exp'  => $expires,
        'jti'  => bin2hex(random_bytes(16)),
        'sub'  => $userId,
        'tid'  => $tenantId,
        'role' => $role,
    ], jwt_secret(), JWT_ALGORITHM);

    return ['token' => $token, 'expires' => $expires];
}

/**
 * Verify a compact JWT and return its claims, or null when it is invalid or expired.
 * Never throws: library errors, a missing library and a missing/short JWT_SECRET are
 * treated as an invalid token (only the exception class or setting name is logged).
 *
 * @return array<string, mixed>|null
 */
function jwt_verify(string $token): ?array
{
    if ($token === '' || strlen($token) > JWT_MAX_TOKEN_LEN || substr_count($token, '.') !== 2) {
        return null;
    }

    try {
        jwt_require_library();
        JWT::$leeway = JWT_CLOCK_LEEWAY;
        // The Key pins the algorithm: the token header cannot choose it.
        $decoded = JWT::decode($token, new Key(jwt_secret(), JWT_ALGORITHM));
    } catch (UnexpectedValueException | DomainException | InvalidArgumentException | TypeError) {
        // Bad signature, expired, not yet valid, malformed, wrong alg. Caught first: the
        // library's ExpiredException etc. extend UnexpectedValueException (a RuntimeException).
        return null;
    } catch (RuntimeException $e) {
        // Missing library or bad JWT_SECRET: a configuration fault, so log it (no secret in the message).
        error_log('[AUTH ERROR] ' . $e->getMessage());
        return null;
    }

    $claims = (array) $decoded;

    // Every claim jwt_issue_for_user() writes must be present: the library only checks
    // nbf / iat / exp when they exist, so a token without them must not pass.
    $valid = ($claims['iss'] ?? null) === JWT_ISSUER
        && ($claims['aud'] ?? null) === JWT_AUDIENCE
        && is_int($claims['exp'] ?? null) && $claims['exp'] > time() - JWT_CLOCK_LEEWAY
        && is_int($claims['nbf'] ?? null)
        && is_int($claims['iat'] ?? null)
        && is_string($claims['jti'] ?? null) && $claims['jti'] !== ''
        && is_int($claims['sub'] ?? null) && $claims['sub'] > 0
        && is_int($claims['tid'] ?? null) && $claims['tid'] > 0
        && is_string($claims['role'] ?? null);

    return $valid ? $claims : null;
}

/**
 * The raw token sent with this request: the HttpOnly cookie, else an Authorization Bearer header.
 */
function jwt_token_from_request(): ?string
{
    $cookie = $_COOKIE[JWT_COOKIE_NAME] ?? null;
    if (is_string($cookie) && $cookie !== '') {
        return $cookie;
    }

    return jwt_bearer_token_from_request();
}

/**
 * The raw token from an "Authorization: Bearer <token>" header only (never the cookie).
 * Used by the API gateway: ignoring the cookie means a browser cannot be made to send
 * an authenticated API request from another site (no ambient credentials, no CSRF).
 */
function jwt_bearer_token_from_request(): ?string
{
    $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
    if (is_string($authorization) && preg_match('/^Bearer\s+(\S+)$/i', trim($authorization), $m) === 1) {
        return $m[1];
    }

    return null;
}

function jwt_request_is_https(): bool
{
    $https = $_SERVER['HTTPS'] ?? '';

    return (is_string($https) && $https !== '' && strtolower($https) !== 'off')
        || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
}

/**
 * Send the token as an HttpOnly cookie that expires with the token.
 */
function jwt_set_cookie(string $token, int $expires): void
{
    if (headers_sent()) {
        return;
    }

    setcookie(JWT_COOKIE_NAME, $token, [
        'expires'  => $expires,
        'path'     => '/',
        'secure'   => jwt_request_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    $_COOKIE[JWT_COOKIE_NAME] = $token;
}

/**
 * Remove the token cookie (logout, or an invalid / expired token).
 */
function jwt_clear_cookie(): void
{
    unset($_COOKIE[JWT_COOKIE_NAME]);

    if (headers_sent()) {
        return;
    }

    setcookie(JWT_COOKIE_NAME, '', [
        'expires'  => time() - 3600,
        'path'     => '/',
        'secure'   => jwt_request_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}
