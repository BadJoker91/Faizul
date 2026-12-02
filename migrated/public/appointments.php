<?php

declare(strict_types=1);

/**
 * MedCare CRM - Appointments Page — PHP 8.3 / PDO port.
 * Used in Module 3 Change Request (MED-102): Follow-up scheduling & consultation fee summary.
 *
 * PHP 8.x compatibility changes:
 *  - dirname(__FILE__) replaced by __DIR__.
 *  - $_GET / $_POST / $_SERVER reads no longer touch a missing key ("Undefined array
 *    key" is a Warning since PHP 8.0). A non-string value (e.g. visit_type[]=x) is
 *    treated as '' instead of raising a TypeError in sanitize_input() / db_escape()
 *    under strict_types.
 *  - Loose == / != comparisons are strict (===, !==).
 *  - consultation_fee (DECIMAL) is returned by pdo_mysql as a string; it is cast to
 *    float before number_format(), which is a TypeError under strict_types otherwise.
 *  - Row values are cast to string before htmlspecialchars() (null is deprecated
 *    since PHP 8.1 and a TypeError under strict_types). APP_NAME is escaped.
 *
 * CLAUDE.md compliance changes:
 *  - Rule 3: interpolated SQL built with db_escape() / db_query() (deprecated shims)
 *    is replaced by prepared statements through db_execute() / db_fetch_one() /
 *    db_fetch_rows() from config/db.php.
 *  - Rule 1: the schedule handler checks that patient_id and doctor_id belong to the
 *    logged-in tenant before inserting (closes the gap flagged in MED-102). The list
 *    query also requires the joined patient and doctor to be in the same tenant, so a
 *    row pointing at another clinic's patient can never show that patient's MRN/name.
 *  - Rule 2: DB errors are logged with the SQLSTATE only, never SQL text or input.
 *
 * Not changed here (business decisions, see MED-102 open questions): the summary bar,
 * the follow-up filter, validation of appointment_date / visit_type values, and CSRF.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/helpers.php';

require_login();

$tenant_id = current_tenant_id();
$notice    = '';

/**
 * Read a request value as a string. Missing or non-string (array) values become ''.
 *
 * @param array<string, mixed> $source
 */
$input = static fn (array $source, string $key): string
    => is_string($source[$key] ?? null) ? $source[$key] : '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $input($_POST, 'action') === 'schedule') {
    $patient_id = (int) $input($_POST, 'patient_id');
    $doctor_id  = (int) $input($_POST, 'doctor_id');
    $appt_date  = $input($_POST, 'appointment_date');
    $visit_type = $input($_POST, 'visit_type');
    $complaint  = sanitize_input($input($_POST, 'chief_complaint'));
    $fee        = (float) $input($_POST, 'consultation_fee');

    try {
        // MED-102 / CLAUDE.md rule 1: patient and doctor must belong to this tenant.
        $owns_patient = db_fetch_one(
            'SELECT id FROM patients WHERE id = :patient_id AND tenant_id = :tenant_id LIMIT 1',
            ['patient_id' => $patient_id, 'tenant_id' => $tenant_id]
        );
        $owns_doctor = db_fetch_one(
            'SELECT id FROM users WHERE id = :doctor_id AND tenant_id = :tenant_id LIMIT 1',
            ['doctor_id' => $doctor_id, 'tenant_id' => $tenant_id]
        );

        if ($owns_patient === null || $owns_doctor === null) {
            $notice = 'Could not schedule appointment: patient or doctor not found for this clinic.';
        } else {
            db_execute(
                'INSERT INTO appointments '
                . '(tenant_id, patient_id, doctor_id, appointment_date, visit_type, status, chief_complaint, consultation_fee) '
                . "VALUES (:tenant_id, :patient_id, :doctor_id, :appointment_date, :visit_type, 'scheduled', :chief_complaint, :consultation_fee)",
                [
                    'tenant_id'        => $tenant_id,
                    'patient_id'       => $patient_id,
                    'doctor_id'        => $doctor_id,
                    'appointment_date' => $appt_date,
                    'visit_type'       => $visit_type,
                    'chief_complaint'  => $complaint,
                    'consultation_fee' => $fee,
                ]
            );
            $notice = 'Appointment scheduled.';
        }
    } catch (PDOException $e) {
        // CLAUDE.md rule 2: log the SQLSTATE only, never the SQL or the submitted values.
        error_log('[APPOINTMENTS] Schedule failed (SQLSTATE ' . (string) $e->getCode() . ')');
        $notice = 'Could not schedule appointment.';
    }
}

$filter_status = $input($_GET, 'status');

$sql = 'SELECT a.id, a.appointment_date, a.visit_type, a.status, a.consultation_fee, '
     . 'p.mrn, p.first_name, p.last_name, u.full_name AS doctor_name '
     . 'FROM appointments a '
     . 'JOIN patients p ON p.id = a.patient_id AND p.tenant_id = a.tenant_id '
     . 'JOIN users u ON u.id = a.doctor_id AND u.tenant_id = a.tenant_id '
     . 'WHERE a.tenant_id = :tenant_id';
$params = ['tenant_id' => $tenant_id];

if ($filter_status !== '') {
    $sql .= ' AND a.status = :status';
    $params['status'] = $filter_status;
}
$sql .= ' ORDER BY a.appointment_date DESC';

try {
    $appointments = db_fetch_rows($sql, $params);
} catch (PDOException $e) {
    // Legacy behaviour was an empty list on query failure; keep that, log the SQLSTATE only.
    error_log('[APPOINTMENTS] List query failed (SQLSTATE ' . (string) $e->getCode() . ')');
    $appointments = [];
}
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Appointments - <?php echo htmlspecialchars(APP_NAME); ?></title>
</head>
<body>
    <h1>Appointments (Clinic Tenant #<?php echo $tenant_id; ?>)</h1>
    <p><a href="index.php">Home</a> | <a href="patients.php">Patients</a> | <a href="billing.php">Billing</a> | <a href="reports.php">Reports</a></p>

    <?php if ($notice !== ''): ?>
        <p><strong><?php echo htmlspecialchars($notice); ?></strong></p>
    <?php endif; ?>

    <table border="1" cellpadding="6">
        <tr>
            <th>Date</th>
            <th>MRN</th>
            <th>Patient</th>
            <th>Doctor</th>
            <th>Type</th>
            <th>Fee</th>
            <th>Status</th>
        </tr>
        <?php foreach ($appointments as $a): ?>
        <tr>
            <td><?php echo htmlspecialchars((string) $a['appointment_date']); ?></td>
            <td><?php echo htmlspecialchars((string) $a['mrn']); ?></td>
            <td><?php echo htmlspecialchars((string) $a['first_name'] . ' ' . (string) $a['last_name']); ?></td>
            <td><?php echo htmlspecialchars((string) $a['doctor_name']); ?></td>
            <td><?php echo htmlspecialchars((string) $a['visit_type']); ?></td>
            <td>$<?php echo number_format((float) $a['consultation_fee'], 2); ?></td>
            <td><?php echo htmlspecialchars((string) $a['status']); ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
</body>
</html>
