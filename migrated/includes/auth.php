<?php

declare(strict_types=1);

/**
 * Authentication & multi-tenant session helpers — PHP 8.3 / PDO port.
 *
 * Changes from the legacy PHP 5.6 version:
 *  - mysql_num_rows() / mysql_fetch_assoc() (removed in PHP 7.0) replaced by the
 *    PDO layer in config/db.php, using prepared statements only (CLAUDE.md rule 3).
 *  - The username is bound as a parameter instead of being escaped and concatenated.
 *  - Passwords are hashed and checked with password_hash() / password_verify()
 *    (docs/coding-standards.md §5). The algorithm is pinned to bcrypt cost 12, the
 *    format already stored by database/seed_php8_tables.sql, instead of PASSWORD_DEFAULT:
 *      * PHP 8.3's PASSWORD_DEFAULT is bcrypt cost 10, so password_needs_rehash() would
 *        flag every stored $2y$12$ hash and silently downgrade it to cost 10.
 *      * A bcrypt hash is always 60 chars, so it also fits the legacy VARCHAR(64) column
 *        (schema_legacy_tables.sql). An argon2id hash (~97 chars) would be silently
 *        truncated there under the non-strict sql_mode set in config/db.php, locking
 *        the account out.
 *  - MD5 is never used to create a hash. It is only used to recognise a legacy
 *    unsalted MD5 value (medcare_legacy_XX) one final time, with a constant-time
 *    comparison. The user's password does not change; the stored value is replaced by
 *    a bcrypt hash of the same password on that successful login. No schema change
 *    and no bulk data migration are needed.
 *  - An unknown or inactive username still runs one bcrypt verification, so response
 *    time does not reveal which usernames exist.
 *  - The session id is regenerated on login (session fixation).
 *  - A successful login also issues a signed JWT (config/jwt.php) in an HttpOnly cookie,
 *    valid for JWT_EXP seconds. require_login() now requires a valid token: the session
 *    alone is no longer enough. While the token is valid the user stays signed in (the
 *    session is rebuilt from the token if it was lost); once it expires or is tampered
 *    with, the session's auth keys are cleared and the user must sign in again.
 *
 * Public function names, the session keys they write, and the call shapes used by
 * public/*.php are unchanged. New: auth_check(), auth_logout().
 *
 * API gateway (public/api.php, routes/api.php):
 *  - auth_verify_credentials() holds the credential check that authenticate_user() used
 *    to do inline; authenticate_user() now calls it and keeps its session / cookie logic.
 *  - auth_api_login(): the login endpoint, the only API call without a token. Returns the
 *    JWT in the response body; no session, no cookie.
 *  - auth_api_user(): every other API call. Bearer header only, stateless, account
 *    re-checked (active, same tenant) on each request.
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/jwt.php';

// The API gateway is stateless (Bearer JWT only): it defines MEDCARE_STATELESS before
// loading this file so no session or session cookie is created for API calls.
if (!defined('MEDCARE_STATELESS') && session_status() === PHP_SESSION_NONE && !headers_sent()) {
    session_start();
}

/** Password hashing policy: bcrypt, cost 12 (matches the $2y$12$ hashes already stored). */
const AUTH_PASSWORD_ALGO    = PASSWORD_BCRYPT;
const AUTH_PASSWORD_OPTIONS = ['cost' => 12];

/**
 * A valid bcrypt cost-12 hash used only to spend the same verification time when
 * no account matches. The result of verifying against it is always discarded.
 */
const AUTH_TIMING_DUMMY_HASH = '$2y$12$dkXxes5G8Ywe8RrMOlXzMuRVcErVmx5mrOBq4EWmze2dEiGzvsFy.';

/**
 * Check credentials and start an authenticated session (browser pages).
 *
 * Parameters are `mixed` on purpose: callers pass raw $_POST values, which can be
 * missing (null) or arrays (username[]=...). Anything that is not a non-empty
 * string is rejected instead of raising a TypeError.
 */
function authenticate_user(mixed $username, mixed $password): bool
{
    $user = auth_verify_credentials($username, $password);
    if ($user === null) {
        return false;
    }

    $userId = (int) $user['id'];

    // Issue the JWT before touching the session: if it cannot be created (e.g. JWT_SECRET
    // missing), the login fails closed instead of leaving a session without a token.
    try {
        $jwt = jwt_issue_for_user($userId, (int) $user['tenant_id'], (string) $user['role']);
    } catch (Exception $e) {
        error_log('[AUTH ERROR] Could not issue token (' . $e::class . ')');

        return false;
    }

    jwt_set_cookie($jwt['token'], $jwt['expires']);

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }

    $_SESSION['user_id']   = $userId;
    $_SESSION['tenant_id'] = (int) $user['tenant_id'];
    $_SESSION['username']  = (string) $user['username'];
    $_SESSION['full_name'] = (string) $user['full_name'];
    $_SESSION['role']      = (string) $user['role'];

    return true;
}

/**
 * Verify a username / password pair. Shared by the login page and the API gateway.
 *
 * On success the login is recorded (last_login) and a legacy MD5 hash, or any hash that
 * differs from the bcrypt cost-12 policy, is replaced by a bcrypt hash of the same password.
 * Touches neither the session nor any cookie.
 *
 * @return array{id: int|string, tenant_id: int|string, username: string, full_name: string, role: string}|null
 *         the users row (without password_hash), or null when the credentials are rejected
 */
function auth_verify_credentials(mixed $username, mixed $password): ?array
{
    if (!is_string($username) || !is_string($password) || $username === '' || $password === '') {
        return null;
    }

    try {
        $user = db_fetch_one(
            'SELECT id, tenant_id, username, full_name, role, password_hash '
            . 'FROM users '
            . 'WHERE username = :username AND is_active = 1 '
            . 'LIMIT 1',
            ['username' => $username]
        );

        if ($user === null) {
            password_verify($password, AUTH_TIMING_DUMMY_HASH); // equalise timing; result ignored
            return null;
        }

        $storedHash = (string) $user['password_hash'];
        $legacyMd5  = is_legacy_md5_hash($storedHash);

        if ($legacyMd5) {
            password_verify($password, AUTH_TIMING_DUMMY_HASH); // equalise timing; result ignored
            $valid = verify_legacy_md5_password($password, $storedHash);
        } else {
            $valid = password_verify($password, $storedHash);
        }

        if (!$valid) {
            return null;
        }

        $userId = (int) $user['id'];

        // Replace a legacy MD5 hash (or any hash that differs from the bcrypt cost-12 policy) with a bcrypt hash
        // of the same password, and record the login, in one statement.
        if ($legacyMd5 || password_needs_rehash($storedHash, AUTH_PASSWORD_ALGO, AUTH_PASSWORD_OPTIONS)) {
            db_execute(
                'UPDATE users SET password_hash = :hash, last_login = NOW() WHERE id = :id',
                [
                    'hash' => password_hash($password, AUTH_PASSWORD_ALGO, AUTH_PASSWORD_OPTIONS),
                    'id'   => $userId,
                ]
            );
        } else {
            db_execute('UPDATE users SET last_login = NOW() WHERE id = :id', ['id' => $userId]);
        }
    } catch (PDOException $e) {
        // Log only the SQLSTATE: never the username, password or SQL text (CLAUDE.md rule 2).
        error_log('[AUTH ERROR] Login query failed (SQLSTATE ' . (string) $e->getCode() . ')');

        return null;
    }

    unset($user['password_hash']);

    return $user;
}

/**
 * API login (the only API call that needs no token): verify the credentials and issue a
 * JWT that is returned to the caller in the response body. Stateless: no session is
 * started and no cookie is set; the client sends the token back as "Authorization: Bearer".
 *
 * @return array{token: string, expires: int, user: array{id: int, tenant_id: int, username: string, full_name: string, role: string}}|null
 *         null when the credentials are rejected
 * @throws RuntimeException when the token cannot be issued (missing library / JWT_SECRET)
 */
function auth_api_login(mixed $username, mixed $password): ?array
{
    $user = auth_verify_credentials($username, $password);
    if ($user === null) {
        return null;
    }

    $principal = auth_principal_from_row($user);
    $jwt       = jwt_issue_for_user($principal['id'], $principal['tenant_id'], $principal['role']);

    return ['token' => $jwt['token'], 'expires' => $jwt['expires'], 'user' => $principal];
}

/**
 * Stateless API authentication: the caller of this request, from a valid Bearer JWT.
 *
 * Only the Authorization header is read (never the cookie, so no CSRF), and no session is
 * used. The account is re-checked on every call (same id AND tenant, still active), so a
 * disabled user loses API access at once instead of when the token expires.
 *
 * @return array{id: int, tenant_id: int, username: string, full_name: string, role: string, exp: int}|null
 *         null when the token is missing, invalid, expired or the account is no longer active
 * @throws RuntimeException when the database cannot be reached (PDOException / CircuitOpenException)
 */
function auth_api_user(): ?array
{
    $token  = jwt_bearer_token_from_request();
    $claims = $token === null ? null : jwt_verify($token);

    if ($claims === null) {
        return null;
    }

    $user = db_fetch_one(
        'SELECT id, tenant_id, username, full_name, role '
        . 'FROM users '
        . 'WHERE id = :id AND tenant_id = :tenant_id AND is_active = 1 '
        . 'LIMIT 1',
        ['id' => (int) $claims['sub'], 'tenant_id' => (int) $claims['tid']]
    );

    if ($user === null) {
        return null;
    }

    // sub / tid / role are signed, so the token's role is authoritative (as in auth_check()).
    $principal         = auth_principal_from_row($user);
    $principal['role'] = (string) $claims['role'];
    $principal['exp']  = (int) $claims['exp'];

    return $principal;
}

/**
 * @param array<string, mixed> $row a users row
 * @return array{id: int, tenant_id: int, username: string, full_name: string, role: string}
 */
function auth_principal_from_row(array $row): array
{
    return [
        'id'        => (int) $row['id'],
        'tenant_id' => (int) $row['tenant_id'],
        'username'  => (string) $row['username'],
        'full_name' => (string) $row['full_name'],
        'role'      => (string) $row['role'],
    ];
}

/**
 * True for an unsalted MD5 hex digest as written by the legacy application.
 */
function is_legacy_md5_hash(string $hash): bool
{
    return preg_match('/^[a-f0-9]{32}$/iD', $hash) === 1;
}

/**
 * One-time check of a password against a legacy unsalted MD5 hash. Used only so the
 * caller can replace that hash with a bcrypt one. Never use it to create or store a hash.
 *
 * @internal Remove once no users.password_hash value matches is_legacy_md5_hash().
 */
function verify_legacy_md5_password(string $password, string $legacyHash): bool
{
    return hash_equals(strtolower($legacyHash), md5($password));
}

/**
 * True when the request carries a valid, unexpired JWT. Keeps the session in step with it:
 *  - invalid / expired / missing token: the cookie and the session's auth keys are cleared;
 *  - valid token whose user or tenant differs from the session (or the session was lost):
 *    the session id is regenerated and the session is rebuilt from the token claims and the
 *    users row (scoped by id AND tenant_id, active accounts only).
 * The token's sub / tid / role are signed, so they are authoritative over the session.
 */
function auth_check(): bool
{
    $token  = jwt_token_from_request();
    $claims = $token === null ? null : jwt_verify($token);

    if ($claims === null) {
        if ($token !== null) {
            jwt_clear_cookie();
        }
        auth_clear_session();

        return false;
    }

    $userId   = (int) $claims['sub'];
    $tenantId = (int) $claims['tid'];

    if (current_user_id() !== $userId || current_tenant_id() !== $tenantId || !isset($_SESSION['username'])) {
        try {
            $user = db_fetch_one(
                'SELECT id, tenant_id, username, full_name, role '
                . 'FROM users '
                . 'WHERE id = :id AND tenant_id = :tenant_id AND is_active = 1 '
                . 'LIMIT 1',
                ['id' => $userId, 'tenant_id' => $tenantId]
            );
        } catch (PDOException | RuntimeException $e) {
            error_log('[AUTH ERROR] Session restore failed (' . $e::class . ')');
            auth_clear_session();

            return false;
        }

        if ($user === null) {
            // Account disabled or removed since the token was issued.
            jwt_clear_cookie();
            auth_clear_session();

            return false;
        }

        if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
            session_regenerate_id(true);
        }

        $_SESSION['username']  = (string) $user['username'];
        $_SESSION['full_name'] = (string) $user['full_name'];
    }

    $_SESSION['user_id']   = $userId;
    $_SESSION['tenant_id'] = $tenantId;
    $_SESSION['role']      = (string) $claims['role'];

    return true;
}

/**
 * Remove the authentication keys from the session (other session data is kept).
 */
function auth_clear_session(): void
{
    unset(
        $_SESSION['user_id'],
        $_SESSION['tenant_id'],
        $_SESSION['username'],
        $_SESSION['full_name'],
        $_SESSION['role']
    );
}

/**
 * Sign out: drop the token cookie and destroy the session.
 */
function auth_logout(): void
{
    jwt_clear_cookie();
    $_SESSION = [];

    if (session_status() === PHP_SESSION_ACTIVE) {
        if (ini_get('session.use_cookies') && !headers_sent()) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires'  => time() - 3600,
                'path'     => $params['path'],
                'domain'   => $params['domain'],
                'secure'   => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => $params['samesite'] ?: 'Lax',
            ]);
        }
        session_destroy();
    }
}

/**
 * Redirect to the login page and stop unless the request carries a valid JWT.
 * Used by every page except public/index.php (the login page).
 */
function require_login(): void
{
    if (!auth_check()) {
        header('Location: index.php');
        exit;
    }
}

function current_tenant_id(): int
{
    return isset($_SESSION['tenant_id']) ? (int) $_SESSION['tenant_id'] : 0;
}

function current_user_id(): int
{
    return isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : 0;
}

function current_user_role(): string
{
    return isset($_SESSION['role']) ? (string) $_SESSION['role'] : '';
}
