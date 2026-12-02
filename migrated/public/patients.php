<?php

declare(strict_types=1);

/**
 * MedCare CRM - Patients Directory (Monolithic Legacy Page) — PHP 8.3 port.
 * Used in:
 *  - Module 2: Request tracing from entry point -> business logic -> DB
 *  - Module 3 & 4: Ticket MED-101 (cross-tenant leak + status=='0' comparison bug)
 *  - Module 7: Extract business logic from a large PHP page into a testable service
 *
 * PHP 8.x compatibility changes (no structural refactoring; that is Module 7):
 *  - PatientManager is built with __construct(PDO, int) instead of the PHP 4-style
 *    constructor PatientManager($tenant_id).
 *  - $_GET / $_POST / $_SERVER reads no longer touch a missing key ("Undefined array
 *    key" is a Warning in PHP 8.0, not a Notice, so the legacy error_reporting mask
 *    does not hide it). A non-string value (e.g. ?q[]=x) is treated as "no filter"
 *    instead of becoming the string "Array".
 *  - Nullable DB columns (dob, phone, insurance_provider) are cast to string before
 *    htmlspecialchars(): passing null is deprecated since PHP 8.1 and is a TypeError
 *    under strict_types.
 *  - Loose == / != comparisons on strings are strict (===, !==).
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../classes/PatientManager.php';

require_login();

$tenant_id = current_tenant_id();
$manager   = new PatientManager(db_pdo(), $tenant_id, redis_cache(), rabbitmq_publisher());
$message   = '';

// Handle inline patient creation (mixed controller + validation + view)
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'create_patient') {
    $res = $manager->createPatient($_POST);
    if (isset($res['error'])) {
        $message = 'Error: ' . $res['error'];
    } else {
        $message = 'Patient created with ID #' . $res['id'];
    }
}

// Missing or non-string query params mean '' ("no filter" in searchPatients).
$keyword = is_string($_GET['q'] ?? null) ? $_GET['q'] : '';
$status  = is_string($_GET['status'] ?? null) ? $_GET['status'] : '';

$patients = $manager->searchPatients($keyword, $status);

// Inline stats calculation (should be extracted to a service in Module 7)
$active_count  = 0;
$pending_count = 0;
foreach ($patients as $p) {
    if ($p['status'] === 'active') {
        $active_count++;
    } elseif ($p['status'] === 'pending') {
        $pending_count++;
    }
}
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Patients - <?php echo htmlspecialchars(APP_NAME); ?></title>
</head>
<body>
    <h1>Patients Directory (Clinic Tenant #<?php echo $tenant_id; ?>)</h1>
    <p>
        <a href="index.php">Home</a> |
        <a href="appointments.php">Appointments</a> |
        <a href="billing.php">Billing</a> |
        <a href="reports.php">Reports</a>
    </p>

    <?php if ($message !== ''): ?>
        <p><strong><?php echo htmlspecialchars($message); ?></strong></p>
    <?php endif; ?>

    <form method="get" action="patients.php">
        <input type="text" name="q" value="<?php echo htmlspecialchars($keyword); ?>" placeholder="Search name or MRN">
        <select name="status">
            <option value="">All Statuses</option>
            <option value="active" <?php if ($status === 'active') echo 'selected'; ?>>Active</option>
            <option value="pending" <?php if ($status === 'pending') echo 'selected'; ?>>Pending</option>
            <option value="inactive" <?php if ($status === 'inactive') echo 'selected'; ?>>Inactive</option>
        </select>
        <button type="submit">Search</button>
    </form>

    <p>Showing <?php echo count($patients); ?> patients (Active: <?php echo $active_count; ?>, Pending: <?php echo $pending_count; ?>)</p>

    <table border="1" cellpadding="6">
        <tr>
            <th>MRN</th>
            <th>Tenant</th>
            <th>Full Name</th>
            <th>DOB</th>
            <th>Phone</th>
            <th>Insurance</th>
            <th>Status</th>
        </tr>
        <?php foreach ($patients as $p): ?>
        <tr>
            <td><?php echo htmlspecialchars((string) $p['mrn']); ?></td>
            <td><?php echo (int) $p['tenant_id']; ?></td>
            <td><?php echo htmlspecialchars((string) $p['full_name']); ?></td>
            <td><?php echo htmlspecialchars((string) $p['dob']); ?></td>
            <td><?php echo htmlspecialchars((string) $p['phone']); ?></td>
            <td><?php echo htmlspecialchars((string) $p['insurance_provider']); ?></td>
            <td><?php echo htmlspecialchars((string) $p['status']); ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
</body>
</html>
