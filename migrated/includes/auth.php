<?php

declare(strict_types=1);

/**
 * Authentication & multi-tenant session helpers — PHP 8.3 / PDO port.
 *
 * Changes from the legacy PHP 5.6 version:
 *  - mysql_num_rows() / mysql_fetch_assoc() (removed in PHP 7.0) replaced by the
 *    PDO layer in config/db.php, using prepared statements only (CLAUDE.md rule 3).
 *  - The username is bound as a parameter instead of being escaped and concatenated.
 *  - Passwords are checked with password_verify(). The PHP 8 schema
 *    (database/schema_php8_tables.sql) stores password_hash() bcrypt/argon2id
 *    values, which the old "password_hash = MD5(...)" SQL comparison could never match.
 *  - Legacy unsalted MD5 hashes are still accepted (constant-time comparison) so
 *    accounts migrated from medcare_legacy_XX can log in, and are re-hashed with
 *    password_hash() on their first successful login.
 *  - The session id is regenerated on login (session fixation).
 *
 * Public function names, the session keys they write, and the call shapes used by
 * public/*.php are unchanged.
 */

require_once __DIR__ . '/../config/db.php';

if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    session_start();
}

/**
 * Check credentials and start an authenticated session.
 *
 * Parameters are `mixed` on purpose: callers pass raw $_POST values, which can be
 * missing (null) or arrays (username[]=...). Anything that is not a non-empty
 * string is rejected instead of raising a TypeError.
 */
function authenticate_user(mixed $username, mixed $password): bool
{
    if (!is_string($username) || !is_string($password) || $username === '' || $password === '') {
        return false;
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
            return false;
        }

        $storedHash = (string) $user['password_hash'];
        $legacyMd5  = is_legacy_md5_hash($storedHash);

        $valid = $legacyMd5
            ? hash_equals(strtolower($storedHash), md5($password))
            : password_verify($password, $storedHash);

        if (!$valid) {
            return false;
        }

        $userId = (int) $user['id'];

        // Upgrade legacy MD5 (or outdated-cost) hashes and record the login in one statement.
        if ($legacyMd5 || password_needs_rehash($storedHash, PASSWORD_DEFAULT)) {
            db_execute(
                'UPDATE users SET password_hash = :hash, last_login = NOW() WHERE id = :id',
                ['hash' => password_hash($password, PASSWORD_DEFAULT), 'id' => $userId]
            );
        } else {
            db_execute('UPDATE users SET last_login = NOW() WHERE id = :id', ['id' => $userId]);
        }
    } catch (PDOException $e) {
        // Log only the SQLSTATE: never the username, password or SQL text (CLAUDE.md rule 2).
        error_log('[AUTH ERROR] Login query failed (SQLSTATE ' . (string) $e->getCode() . ')');

        return false;
    }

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
 * True for an unsalted MD5 hex digest as written by the legacy application.
 */
function is_legacy_md5_hash(string $hash): bool
{
    return preg_match('/^[a-f0-9]{32}$/iD', $hash) === 1;
}

/**
 * Redirect to the login page and stop unless a user and tenant are in the session.
 */
function require_login(): void
{
    if (current_user_id() <= 0 || current_tenant_id() <= 0) {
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
