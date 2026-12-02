# MED-102 Change Request Output — Appointments Summary Bar & Tenant Validation on Schedule

- **Ticket**: `tickets/MED-102_change_request_appointment_reminder.md`
- **Target file**: `public/appointments.php` (PHP 5.6, legacy `config/db.php` `mysql_*` helpers)
- **Files reviewed, not changed**: `public/appointments.php`, `config/db.php`, `includes/auth.php`, `database/schema.sql`, `database/seed.sql`
- **Scope**: Change request only. **No code has been modified and no code has been executed.** The diffs below are *proposed* and have not been applied. The developer implements and verifies them.
- **Constraints**: PHP 5.6 compatible. Stay on the existing `db.php` helpers (no PDO, no PHP 8 migration). No logic beyond what the ticket asks for.

---

## 1. Business Requirement

Receptionists need a **summary bar** at the top of the Appointments screen. For the logged-in clinic (`tenant_id`) it shows:

| # | Item | Definition |
|---|------|------------|
| 1 | Total scheduled appointments | `COUNT(*)` of appointments with `status = 'scheduled'` for the current `tenant_id` |
| 2 | Total projected consultation fees | `SUM(consultation_fee)` of the same scheduled appointments |
| 3 | Follow-up quick filter | A link that limits the list to `visit_type = 'follow_up'` |

**Security gap (QA audit):** `POST /appointments.php` with `action=schedule` does not check that the submitted `patient_id` and `doctor_id` belong to the logged-in `tenant_id`.

---

## 2. Current Behaviour Analysis

### 2.1 Schedule handler — no tenant ownership check (`public/appointments.php:15-33`)

```php
$patient_id  = (int)$_POST['patient_id'];
$doctor_id   = (int)$_POST['doctor_id'];
...
// Note: Missing check that $patient_id and $doctor_id belong to $tenant_id!
$sql = "INSERT INTO appointments (tenant_id, patient_id, doctor_id, ...) VALUES ($tenant_id, $patient_id, $doctor_id, ...)";
```

- The IDs are cast to `int`, so there is no SQL injection here. They are never checked against `patients.tenant_id` or `users.tenant_id`.
- The foreign keys (`fk_appt_patient`, `fk_appt_doctor`) only check that the row **exists**, not that it belongs to the same tenant.
- **Impact:** a user in Clinic 1 can post `patient_id=5` (a Clinic 2 patient) or `doctor_id=5` (a Clinic 2 doctor). The resulting appointment is stored under `tenant_id=1`. The list query then JOINs it and **shows Clinic 2's patient MRN and name to Clinic 1**. This is a cross-tenant PII leak.

### 2.2 List screen — no summary, no visit-type filter (`public/appointments.php:35-47`, `56-63`)

- The only filter is `status` (`$_GET['status']`).
- There is no aggregate query for counts or fees, and the HTML has no summary section.

---

## 3. Proposed Changes (NOT APPLIED)

### CR-1 — Validate patient and doctor belong to the tenant (POST schedule)

Replace the "Missing check" comment and wrap the existing INSERT. The checks reuse `db_query()` / `db_fetch_all()` from `config/db.php`.

```diff
     $fee         = (float)$_POST['consultation_fee'];

-    // Note: Missing check that $patient_id and $doctor_id belong to $tenant_id!
-    $sql = "INSERT INTO appointments "
-         . "(tenant_id, patient_id, doctor_id, appointment_date, visit_type, status, chief_complaint, consultation_fee) "
-         . "VALUES ($tenant_id, $patient_id, $doctor_id, '$appt_date', '$visit_type', 'scheduled', '$complaint', $fee)";
-
-    if (db_query($sql)) {
-        $notice = 'Appointment scheduled.';
-    } else {
-        $notice = 'Could not schedule appointment.';
-    }
+    // MED-102 CR-1: patient and doctor must belong to the logged-in tenant.
+    $owns_patient = db_fetch_all(db_query(
+        "SELECT id FROM patients WHERE id = $patient_id AND tenant_id = $tenant_id LIMIT 1"));
+    $owns_doctor  = db_fetch_all(db_query(
+        "SELECT id FROM users WHERE id = $doctor_id AND tenant_id = $tenant_id LIMIT 1"));
+
+    if (count($owns_patient) == 0 || count($owns_doctor) == 0) {
+        $notice = 'Could not schedule appointment: patient or doctor not found for this clinic.';
+    } else {
+        $sql = "INSERT INTO appointments "
+             . "(tenant_id, patient_id, doctor_id, appointment_date, visit_type, status, chief_complaint, consultation_fee) "
+             . "VALUES ($tenant_id, $patient_id, $doctor_id, '$appt_date', '$visit_type', 'scheduled', '$complaint', $fee)";
+
+        if (db_query($sql)) {
+            $notice = 'Appointment scheduled.';
+        } else {
+            $notice = 'Could not schedule appointment.';
+        }
+    }
```

Notes:
- `$patient_id`, `$doctor_id` and `$tenant_id` are already integers, so interpolating them is safe.
- One generic message covers both failures, so it does not reveal whether an ID exists in another tenant.
- Only the tenant check is added. A role check (`role = 'doctor'`) and an `is_active` check are **out of scope** (see section 4).

### CR-2 — Summary query (scheduled count and projected fees)

Add this after the list query (`$appointments = ...`), before `?>`:

```diff
 $appointments = db_fetch_all(db_query($sql));
+
+// MED-102 CR-2: Summary bar figures for the current clinic (scheduled only).
+$summary_sql = "SELECT COUNT(*) AS total_scheduled, "
+             . "COALESCE(SUM(consultation_fee), 0) AS projected_fees "
+             . "FROM appointments "
+             . "WHERE tenant_id = $tenant_id AND status = 'scheduled'";
+$summary_rows = db_fetch_all(db_query($summary_sql));
+$summary = isset($summary_rows[0])
+    ? $summary_rows[0]
+    : array('total_scheduled' => 0, 'projected_fees' => 0);
 ?>
```

- The summary is **clinic-wide**. It ignores the list filters (`status` and `visit_type`), so the figures stay the same whichever filter is active.
- `COALESCE` returns `0.00` instead of `NULL` when there are no scheduled rows.

### CR-3 — Follow-up quick filter (`visit_type = 'follow_up'`)

The filter goes next to the existing `status` filter. It uses a whitelist, so only the literal `follow_up` is accepted.

```diff
 $filter_status = isset($_GET['status']) ? db_escape($_GET['status']) : '';
+// MED-102 CR-3: Quick filter — only 'follow_up' is accepted.
+$filter_visit_type = (isset($_GET['visit_type']) && $_GET['visit_type'] === 'follow_up') ? 'follow_up' : '';
 $sql = "SELECT a.*, p.mrn, p.first_name, p.last_name, u.full_name AS doctor_name "
 ...
 if ($filter_status != '') {
     $sql .= " AND a.status = '$filter_status'";
 }
+if ($filter_visit_type != '') {
+    $sql .= " AND a.visit_type = 'follow_up'";
+}
 $sql .= " ORDER BY a.appointment_date DESC";
```

- Any other value (including injection attempts) is ignored, and the full list is shown.
- It can be combined with `status`, e.g. `?visit_type=follow_up&status=scheduled`.

### CR-4 — Summary bar HTML

The bar goes between the navigation `<p>` and the notice. It uses the same plain-HTML style as the rest of the page.

```diff
     <p><a href="index.php">Home</a> | <a href="patients.php">Patients</a> | <a href="billing.php">Billing</a> | <a href="reports.php">Reports</a></p>

+    <!-- MED-102 CR-4: Summary bar -->
+    <table border="1" cellpadding="6">
+        <tr>
+            <td><strong>Scheduled appointments:</strong> <?php echo (int)$summary['total_scheduled']; ?></td>
+            <td><strong>Projected consultation fees:</strong> $<?php echo number_format((float)$summary['projected_fees'], 2); ?></td>
+            <td>
+                <strong>Quick filter:</strong>
+                <?php if ($filter_visit_type == 'follow_up'): ?>
+                    Follow-ups only | <a href="appointments.php">All</a>
+                <?php else: ?>
+                    <a href="appointments.php?visit_type=follow_up">Follow-ups only</a> | All
+                <?php endif; ?>
+            </td>
+        </tr>
+    </table>
+    <br>
+
     <?php if ($notice != ''): ?>
```

- Numbers are printed with `(int)` / `number_format(..., 2)`, so there is no XSS risk. No raw user input is echoed.

---

## 4. Open Questions from the Ticket — Proposed Answers

| Question | Proposed answer in this CR |
|----------|---------------------------|
| Exclude `cancelled` / `no_show` from projected fees? | **Yes.** The summary counts `status = 'scheduled'` only, so cancelled, no_show and completed rows are excluded. |
| Doctors see only their own appointments, or all clinic appointments? | **Unchanged.** All clinic appointments are shown, as today. Per-doctor scoping is a separate CR. |
| PDO now or stay on `db.php`? | **Stay on `db.php`** until the PHP 8 migration. Every new query uses `db_query` / `db_fetch_all` / integer interpolation. |
| *(new)* Must `doctor_id` have `role = 'doctor'` and be `is_active = 1`? | **Out of scope.** Raise it with the Product Owner as a follow-up. |

---

## 5. PHP 5.6 Compatibility Notes

- No `??` null-coalescing (it is PHP 7+). Use `isset() ? : `.
- No scalar type hints or return types.
- `array()` syntax for consistency with the legacy codebase.
- `===` is used in the `visit_type` whitelist to avoid PHP 5.6 loose-comparison surprises (see MED-101 Bug 2).

---

## 6. Acceptance Criteria and Manual Test Steps (for the developer)

Use the seed data in `database/seed.sql`.

| # | Login / Action | Expected |
|---|----------------|----------|
| 1 | Tenant 1 → open `appointments.php` | Summary: **2** scheduled (ids 3, 4), **$155.00** (95.00 + 60.00) |
| 2 | Tenant 1 → `?visit_type=follow_up` | Lists ids **2 and 4** only. Summary still shows 2 / $155.00 |
| 3 | Tenant 1 → `?visit_type=follow_up&status=scheduled` | Lists id **4** only |
| 4 | Tenant 1 → `?visit_type=x' OR 1=1-- ` | Filter is ignored and all 4 tenant-1 rows are listed. No SQL error in the log |
| 5 | Tenant 1 → POST schedule `patient_id=5` (tenant 2), `doctor_id=2` | Rejected: "patient or doctor not found for this clinic". No row inserted |
| 6 | Tenant 1 → POST schedule `patient_id=1`, `doctor_id=5` (tenant 2) | Rejected. No row inserted |
| 7 | Tenant 1 → POST schedule `patient_id=1`, `doctor_id=2` | "Appointment scheduled." The summary count goes up by 1 and the fee total by the entered fee |
| 8 | Tenant 2 → open `appointments.php` | Summary: **1** scheduled / **$45.00**. No tenant-1 data visible |
| 9 | `php -l public/appointments.php` in the PHP 5.6 container | No syntax errors |

To check that no row was inserted for 5 and 6, run `SELECT COUNT(*) FROM appointments;` before and after.

---

## 7. Status

**Pending implementation and verification by the developer.** `public/appointments.php` has **not** been modified, and no code was executed while preparing this change request.
