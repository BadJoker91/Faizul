<?php

declare(strict_types=1);

/**
 * Utility Functions — PHP 8.3 compatibility port of the legacy PHP 5.x helpers.
 *
 * Scope: syntax / removed-API compatibility only. Business logic (notably the
 * MED-103 invoice formula) is intentionally preserved unchanged and is pinned by
 * tests/BaselineInvoiceHelperTest.php.
 */

require_once __DIR__ . '/../config/config.php';

/**
 * Input sanitizer.
 *
 * PHP 8.0: get_magic_quotes_gpc() was removed. It has always returned false
 * since PHP 5.4, so the stripslashes() branch was dead code and is dropped.
 * Null is still accepted (legacy trim(null) returned '').
 */
function sanitize_input(?string $value): string
{
    return trim((string) $value);
}

/**
 * Validate email.
 *
 * PHP 7.0: eregi() was removed; replaced with an equivalent case-insensitive
 * preg_match(). The pattern is unchanged. The `D` modifier keeps POSIX `$`
 * semantics (end of string only, no trailing newline allowed).
 */
function validate_email_legacy(string $email): bool
{
    return preg_match('/^[a-z0-9._-]+@[a-z0-9.-]+\.[a-z]{2,6}$/iD', $email) === 1;
}

/**
 * Validate phone number.
 *
 * PHP 7.0: ereg() was removed; replaced with an equivalent preg_match().
 */
function validate_phone_legacy(string $phone): bool
{
    return preg_match('/^\+?[0-9\-]{7,18}$/D', $phone) === 1;
}

/**
 * Parse comma-separated tags.
 *
 * PHP 7.0: split() was removed; the delimiter is a literal comma, so explode()
 * is an exact replacement.
 *
 * @return list<string>
 */
function parse_tags_legacy(?string $tag_string): array
{
    if (empty($tag_string)) {
        return [];
    }
    return explode(',', $tag_string);
}

/**
 * Format tags list.
 *
 * PHP 8.0: implode($pieces, $glue) argument order was removed; uses implode($glue, $pieces).
 *
 * @param array<int|string, scalar> $tags
 */
function format_tags_legacy(array $tags): string
{
    return implode(', ', $tags);
}

/**
 * Calculate invoice totals.
 *
 * PHP 8.0: an optional parameter before a required one is deprecated and its
 * default was already ignored (the parameter was effectively required). The
 * misleading `= 0` default on $discount_percent is removed; parameter order,
 * names and required count (2) are unchanged, so every existing call site keeps
 * working.
 *
 * KNOWN BUSINESS BUG — INTENTIONALLY PRESERVED (Ticket MED-103): tax is applied
 * before deducting insurance coverage, and total_due is not guarded against
 * going negative. Fixing this is a separate business-rule change pending Finance
 * confirmation; do not alter the math in a compatibility commit.
 *
 * @return array{subtotal: float, discount_amount: float, insurance_coverage: float, tax_amount: float, total_due: float}
 */
function calculate_invoice_total(
    float $discount_percent,
    float $subtotal,
    float $insurance_coverage = 0.0,
    float $tax_rate = TAX_RATE
): array {
    $discount_amount = $subtotal * ($discount_percent / 100);
    $after_discount  = $subtotal - $discount_amount;
    $tax_amount      = round($after_discount * $tax_rate, 2);
    $total_due       = round($after_discount - $insurance_coverage + $tax_amount, 2);

    return [
        'subtotal'           => round($subtotal, 2),
        'discount_amount'    => round($discount_amount, 2),
        'insurance_coverage' => round($insurance_coverage, 2),
        'tax_amount'         => $tax_amount,
        'total_due'          => $total_due,
    ];
}

/**
 * Encrypt a sensitive patient note.
 *
 * PHP 7.2: the mcrypt extension was removed, so on PHP 8 the legacy code always
 * took the "fallback" branch and stored the note as plain base64 (no encryption).
 * Ported to OpenSSL using the same algorithm family (MCRYPT_RIJNDAEL_128 == AES
 * block, CBC mode) and the same key / IV derivation. The legacy 23-byte key is
 * NUL-padded to 24 bytes (AES-192), which is how mcrypt treated short keys.
 * The plaintext fallback is removed: failure now throws instead of silently
 * storing unencrypted PHI.
 *
 * NOTE: the static key from config and the key-derived (non-random) IV are
 * pre-existing weaknesses kept as-is; they need a separate security change.
 */
function encrypt_note_legacy(string $plaintext): string
{
    $key = str_pad(LEGACY_CRYPTO_KEY, 24, "\0");
    $iv  = substr(md5(LEGACY_CRYPTO_KEY), 0, 16);

    $ciphertext = openssl_encrypt($plaintext, 'aes-192-cbc', $key, OPENSSL_RAW_DATA, $iv);
    if ($ciphertext === false) {
        throw new RuntimeException('Failed to encrypt patient note.');
    }

    return base64_encode($ciphertext);
}

/**
 * Application logger.
 *
 * PCI DSS / PII HAZARD (Module 2) — NOT FIXED IN THIS COMPATIBILITY PASS:
 * logs raw context arrays directly to disk without redacting national_id,
 * card_number, or clinical notes.
 *
 * @param array<string, mixed> $context
 */
function log_crm_event(string $level, string $message, array $context = []): void
{
    $timestamp = date('Y-m-d H:i:s');
    $line = sprintf("[%s] [%s] %s %s\n", $timestamp, strtoupper($level), $message, json_encode($context));
    @file_put_contents(LOG_FILE, $line, FILE_APPEND);
}
