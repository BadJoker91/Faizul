<?php

declare(strict_types=1);

/**
 * MedCare CRM - Clinic Revenue & Doctor Utilization Report (PHP 8.3 / PDO port)
 * Used in:
 *  - Module 5: Compatibility checklist exercise
 *  - Module 6: AI-assisted migration workshop
 *  - Module 9: Maintenance ticket MED-104
 *  - Module 11: Capstone (MED-105)
 *
 * PHP 5.x -> 8.x blockers fixed in this port:
 *  1. mysql_* calls via db.php -> PDO prepared statement
 *  2. each() loop (removed in PHP 8.0)
 *  3. create_function() (removed in PHP 8.0)
 *  4. switch statement using 'continue' expecting to skip outer foreach (Warning in PHP 7.3+)
 *  5. implode($array, ',') reversed arguments (removed in PHP 8.0)
 *  6. count($null_var) -> TypeError in PHP 8.0
 *  7. Undefined array keys $_GET['from'] / $_GET['to'] -> validated with ?? and Y-m-d check
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/helpers.php';

require_login();
$tenant_id = current_tenant_id();

/**
 * Read a Y-m-d date from the query string.
 * PHP 8: missing keys raise "Undefined array key" warnings, and an array value
 * (?from[]=x) would raise a TypeError in htmlspecialchars()/urlencode().
 * Anything that is not a real calendar date is treated as "not set".
 */
function report_date_param(string $key): string
{
    $value = $_GET[$key] ?? '';
    if (!is_string($value)) {
        return '';
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

    return ($date !== false && $date->format('Y-m-d') === $value) ? $value : '';
}

$from = report_date_param('from');
$to   = report_date_param('to');

// PDO prepared statement instead of interpolated SQL (CLAUDE.md rule 3).
// Every joined tenant table is scoped to the invoice's tenant (CLAUDE.md rule 1).
$sql = 'SELECT i.invoice_no, i.status, i.total_due, i.amount_paid, i.issued_date, '
     . 'p.mrn, p.first_name, p.last_name, u.full_name AS doctor_name '
     . 'FROM invoices i '
     . 'JOIN patients p ON p.id = i.patient_id AND p.tenant_id = i.tenant_id '
     . 'LEFT JOIN appointments a ON a.id = i.appointment_id AND a.tenant_id = i.tenant_id '
     . 'LEFT JOIN users u ON u.id = a.doctor_id AND u.tenant_id = i.tenant_id '
     . 'WHERE i.tenant_id = :tenant_id';
$params = ['tenant_id' => $tenant_id];

if ($from !== '' && $to !== '') {
    $sql .= ' AND i.issued_date BETWEEN :date_from AND :date_to';
    $params['date_from'] = $from;
    $params['date_to']   = $to;
}
$sql .= ' ORDER BY i.issued_date DESC';

$rows = db_fetch_rows($sql, $params);

$summary_by_doctor = [];
$grand_total       = 0.0;
$collected_total   = 0.0;

// PHP 8.0: each() was removed -> foreach.
foreach ($rows as $row) {
    switch ($row['status']) {
        case 'void':
            // PHP 7.3+: bare `continue` inside switch acts as `break` (compile warning).
            // Intent is to skip voided invoices: `continue 2` targets the foreach.
            continue 2;
        case 'paid':
        case 'partial':
        case 'unpaid':
            $doc = !empty($row['doctor_name']) ? (string) $row['doctor_name'] : 'Unassigned';
            if (!isset($summary_by_doctor[$doc])) {
                $summary_by_doctor[$doc] = ['doctor' => $doc, 'billed' => 0.0, 'collected' => 0.0, 'invoices' => []];
            }
            // DECIMAL columns arrive as strings from pdo_mysql; cast explicitly.
            $summary_by_doctor[$doc]['billed']     += (float) $row['total_due'];
            $summary_by_doctor[$doc]['collected']  += (float) $row['amount_paid'];
            $summary_by_doctor[$doc]['invoices'][]  = (string) $row['invoice_no'];
            $grand_total     += (float) $row['total_due'];
            $collected_total += (float) $row['amount_paid'];
            break;
    }
}

// PHP 8.0: create_function() was removed -> closure.
// The spaceship operator returns an int; the old `$b - $a` returned a float,
// which usort() truncates to int (e.g. 0.5 -> 0 = "equal").
$doctor_list = array_values($summary_by_doctor);
if (count($doctor_list) > 1) {
    usort($doctor_list, static fn(array $a, array $b): int => $b['billed'] <=> $a['billed']);
}

// Optional CSV export
if (isset($_GET['export']) && $_GET['export'] == 'csv') {
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="clinic_report.csv"');
    echo "Doctor,Billed,Collected,Invoices\n";
    foreach ($doctor_list as $item) {
        // PHP 8.0: implode($pieces, $glue) was removed -> implode($glue, $pieces).
        $inv_list = implode('; ', $item['invoices']);
        echo sprintf("\"%s\",%.2f,%.2f,\"%s\"\n", $item['doctor'], $item['billed'], $item['collected'], $inv_list);
    }
    exit;
}
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Clinic Reports - <?php echo htmlspecialchars(APP_NAME); ?></title>
</head>
<body>
    <h1>Clinic Revenue Report (Tenant #<?php echo $tenant_id; ?>)</h1>
    <p><a href="index.php">Home</a> | <a href="patients.php">Patients</a> | <a href="appointments.php">Appointments</a> | <a href="billing.php">Billing</a></p>

    <form method="get" action="reports.php">
        From: <input type="date" name="from" value="<?php echo htmlspecialchars($from); ?>">
        To: <input type="date" name="to" value="<?php echo htmlspecialchars($to); ?>">
        <button type="submit">Filter</button>
        <a href="reports.php?from=<?php echo urlencode($from); ?>&amp;to=<?php echo urlencode($to); ?>&amp;export=csv">Export CSV</a>
    </form>

    <p>Total Billed: <strong>$<?php echo number_format($grand_total, 2); ?></strong> |
       Total Collected: <strong>$<?php echo number_format($collected_total, 2); ?></strong> |
       Outstanding: <strong>$<?php echo number_format($grand_total - $collected_total, 2); ?></strong></p>

    <table border="1" cellpadding="6">
        <tr>
            <th>Doctor</th>
            <th>Invoices</th>
            <th>Total Billed</th>
            <th>Total Collected</th>
        </tr>
        <?php foreach ($doctor_list as $doc): ?>
        <tr>
            <td><?php echo htmlspecialchars($doc['doctor']); ?></td>
            <td><?php echo htmlspecialchars(format_tags_legacy($doc['invoices'])); ?></td>
            <td>$<?php echo number_format($doc['billed'], 2); ?></td>
            <td>$<?php echo number_format($doc['collected'], 2); ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
</body>
</html>
