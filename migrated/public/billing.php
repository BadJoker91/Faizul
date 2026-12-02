<?php

declare(strict_types=1);

/**
 * MedCare CRM - Billing & Invoices Page — PHP 8.3 / PDO port.
 * Used in Module 4 (Baseline), Module 8 (Database Access & Transactions - MED-103)
 *
 * PHP 8.x compatibility changes:
 *  - dirname(__FILE__) replaced by __DIR__.
 *  - $_GET / $_POST / $_SERVER reads no longer touch a missing key ("Undefined array
 *    key" is a Warning since PHP 8.0). A non-string value (e.g. amount[]=x) is treated
 *    as '' instead of reaching (float) / (int) casts or typed functions as an array.
 *  - Loose == / != comparisons are strict (===, !==).
 *  - Values are cast to the types the callee declares before the call: under
 *    strict_types, calculate_invoice_total() (float params) and number_format()
 *    (float) throw a TypeError on the numeric strings pdo_mysql returns for DECIMAL
 *    columns. htmlspecialchars() gets a (string) cast (null is deprecated since 8.1
 *    and a TypeError under strict_types). APP_NAME is escaped.
 *  - Database failures from the PDO layer (PDOException / RuntimeException) are caught
 *    and logged with the SQLSTATE only, instead of ending the page with an uncaught
 *    exception that could display driver details.
 *
 * CLAUDE.md compliance changes:
 *  - Rule 2 (PCI DSS): the raw card number from the request is no longer passed to
 *    BillingManager::recordPayment(), which writes that argument to the application log.
 *    Only a masked value (last 4 digits) is passed.
 *    BillingManager also reduces it to the last 4 digits before logging (defence in depth).
 *  - Rule 1 / Rule 3: this page holds no SQL. Tenant scoping, prepared statements, the
 *    payment transaction and MED-103 amount validation (<= 0 / overpayment) are in
 *    classes/BillingManager.php.
 *
 * Not changed here: the invoice total formula (MED-103, pending Finance confirmation)
 * and CSRF protection.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../classes/BillingManager.php';

require_login();

$tenant_id = current_tenant_id();
$billing   = new BillingManager($tenant_id, redis_cache(), rabbitmq_publisher());
$notice    = '';

/**
 * Read a request value as a string. Missing or non-string (array) values become ''.
 *
 * @param array<string, mixed> $source
 */
$input = static fn (array $source, string $key): string
    => is_string($source[$key] ?? null) ? $source[$key] : '';

/**
 * PCI DSS: reduce a card number to its last 4 digits (e.g. "****1234"), or '' if
 * fewer than 4 digits were entered. The full number never leaves this page.
 */
$mask_card = static function (string $raw): string {
    $digits = preg_replace('/\D+/', '', $raw) ?? '';

    return strlen($digits) >= 4 ? '****' . substr($digits, -4) : '';
};

$request_method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action         = $input($_POST, 'action');

if ($request_method === 'POST' && $action === 'record_payment') {
    try {
        $res = $billing->recordPayment(
            (int) $input($_POST, 'invoice_id'),
            (float) $input($_POST, 'amount'),
            $input($_POST, 'payment_method'),
            current_user_id(),
            $mask_card($input($_POST, 'card_number'))
        );

        if (isset($res['error'])) {
            $notice = 'Payment error: ' . (string) $res['error'];
        } else {
            $notice = 'Payment recorded (' . (string) $res['reference_no'] . '). New status: ' . (string) $res['status'];
        }
    } catch (RuntimeException $e) {
        // PDOException extends RuntimeException. CLAUDE.md rule 2: log the code only,
        // never SQL text, amounts or card data.
        error_log('[BILLING] Record payment failed (code ' . (string) $e->getCode() . ')');
        $notice = 'Payment error: the payment could not be recorded.';
    }
}

if ($request_method === 'POST' && $action === 'preview_total') {
    $calc = calculate_invoice_total(
        (float) $input($_POST, 'discount_percent'),
        (float) $input($_POST, 'subtotal'),
        (float) $input($_POST, 'insurance_coverage')
    );
    $notice = 'Preview Total Due: $' . number_format($calc['total_due'], 2)
            . ' (Tax: $' . number_format($calc['tax_amount'], 2) . ')';
}

$status = $input($_GET, 'status');

try {
    // Legacy semantics: no status filter when the parameter is missing or empty.
    $invoices = $billing->listInvoices($status !== '' ? $status : null);
} catch (RuntimeException $e) {
    // Legacy behaviour was an empty list on query failure; keep that, log the code only.
    error_log('[BILLING] List invoices failed (code ' . (string) $e->getCode() . ')');
    $invoices = [];
}
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Billing - <?php echo htmlspecialchars(APP_NAME); ?></title>
</head>
<body>
    <h1>Billing &amp; Invoices (Clinic Tenant #<?php echo $tenant_id; ?>)</h1>
    <p><a href="index.php">Home</a> | <a href="patients.php">Patients</a> | <a href="appointments.php">Appointments</a> | <a href="reports.php">Reports</a></p>

    <?php if ($notice !== ''): ?>
        <p><strong><?php echo htmlspecialchars($notice); ?></strong></p>
    <?php endif; ?>

    <table border="1" cellpadding="6">
        <tr>
            <th>Invoice #</th>
            <th>MRN</th>
            <th>Patient</th>
            <th>Subtotal</th>
            <th>Discount %</th>
            <th>Insurance</th>
            <th>Tax</th>
            <th>Total Due</th>
            <th>Paid</th>
            <th>Status</th>
        </tr>
        <?php foreach ($invoices as $inv): ?>
        <tr>
            <td><?php echo htmlspecialchars((string) $inv['invoice_no']); ?></td>
            <td><?php echo htmlspecialchars((string) $inv['mrn']); ?></td>
            <td><?php echo htmlspecialchars((string) $inv['first_name'] . ' ' . (string) $inv['last_name']); ?></td>
            <td>$<?php echo number_format((float) $inv['subtotal'], 2); ?></td>
            <td><?php echo number_format((float) $inv['discount_percent'], 2); ?>%</td>
            <td>$<?php echo number_format((float) $inv['insurance_coverage'], 2); ?></td>
            <td>$<?php echo number_format((float) $inv['tax_amount'], 2); ?></td>
            <td>$<?php echo number_format((float) $inv['total_due'], 2); ?></td>
            <td>$<?php echo number_format((float) $inv['amount_paid'], 2); ?></td>
            <td><?php echo htmlspecialchars((string) $inv['status']); ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
</body>
</html>
