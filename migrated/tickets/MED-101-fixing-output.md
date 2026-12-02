# MED-101 Fix Output — Patient Search Tenant Leak & "Pending" Status Filter

- **Ticket**: `tickets/MED-101_bug_patient_search_tenant_leak.md`
- **File changed**: `classes/PatientManager.php` (method `searchPatients()` only)
- **Files reviewed, not changed**: `public/patients.php`, `config/db.php`, `logs/app.log`, `docs/architecture.md`
- **Scope**: Minimal bug fix only. No new logic, no refactoring, no PHP 8 migration work.
- **Code executed?** No. Verification is left to the reviewer (steps below).

---

## Root Cause Analysis

### Bug 1 — Cross-tenant leak (Security / Data Isolation)

**Trace:** `public/patients.php:30-33` reads `$_GET['q']` → `PatientManager::searchPatients()` → builds SQL → `db_query()` in `config/db.php`.

The keyword clause was appended without parentheses:

```sql
WHERE tenant_id = 1 AND first_name LIKE '%Chua%' OR last_name LIKE '%Chua%' OR mrn = 'Chua'
```

In SQL, `AND` binds tighter than `OR`, so MySQL evaluates this as:

```sql
WHERE (tenant_id = 1 AND first_name LIKE '%Chua%')
   OR last_name LIKE '%Chua%'          -- no tenant check!
   OR mrn = 'Chua'                     -- no tenant check!
```

So any patient in **any** tenant whose `last_name` or `mrn` matched was returned. This is why `MRN-2001` Liam Chua (`tenant_id = 2`) appeared. It also matches `logs/app.log` line 4:
`Search query returned 2 rows for tenant_id=1 keyword="Chua" (expected 1; tenant_id=2 row leaked)`.

### Bug 2 — `status=pending` ignored (loose comparison)

```php
if ($status != '' && $status != 0) {
```

On **PHP 5.6** (production), comparing a non-numeric string to an integer converts the string to a number: `'pending' == 0` is `TRUE`. So `'pending' != 0` is `FALSE` and the status filter was **never** added. The same applied to `active` and `inactive`, which is why every status was returned.

On **PHP 8.x**, `'pending' == 0` is `FALSE` (the integer is compared as a string), so behaviour differs between versions. That breaks the "identical on 5.6 and 8.3" acceptance criterion.

---

## Changes Made

### Change 1 — Group the OR conditions (`classes/PatientManager.php`, keyword block)

```diff
-            // INTENTIONAL BUG: Missing parentheses around OR conditions -> cross-tenant leak!
-            $sql .= " AND first_name LIKE '%" . $safe . "%' OR last_name LIKE '%" . $safe . "%' OR mrn = '" . $safe . "'";
+            // MED-101 FIX: OR conditions grouped in parentheses so tenant_id scoping always applies.
+            $sql .= " AND (first_name LIKE '%" . $safe . "%' OR last_name LIKE '%" . $safe . "%' OR mrn = '" . $safe . "')";
```

Resulting SQL for `"Chua"` as tenant 1:

```sql
SELECT ... FROM patients
WHERE tenant_id = 1 AND (first_name LIKE '%Chua%' OR last_name LIKE '%Chua%' OR mrn = 'Chua')
ORDER BY last_name ASC, first_name ASC
```

### Change 2 — Strict string comparison for status (`classes/PatientManager.php`, status block)

```diff
-        if ($status != '' && $status != 0) {
+        // MED-101 FIX: Strict string comparison (no loose 'pending' == 0 juggling).
+        // '' and '0' still mean "all statuses"; identical result on PHP 5.6 and PHP 8.x.
+        if ((string)$status !== '' && (string)$status !== '0') {
```

Why the `(string)` cast: `$status` comes from `$_GET['status']`, which may be `null` when the parameter is missing. `(string)null` is `''`, so a missing parameter still means "all statuses". Without the cast, `null !== ''` would be `TRUE` and add `AND status = ''`, which returns zero rows. An integer `0` from an internal caller becomes `'0'` and is also handled.

### Behaviour table (same on PHP 5.6 and PHP 8.3)

| `$status` input       | Old (PHP 5.6)  | Old (PHP 8.x)  | New (both)     |
|-----------------------|----------------|----------------|----------------|
| `null` (param absent) | all statuses   | all statuses   | all statuses   |
| `''`                  | all statuses   | all statuses   | all statuses   |
| `'0'`                 | all statuses   | all statuses   | all statuses   |
| `'pending'`           | **all (bug)**  | pending only   | pending only   |
| `'active'`            | **all (bug)**  | active only    | active only    |
| `'inactive'`          | **all (bug)**  | inactive only  | inactive only  |

---

## Intentionally Not Changed (out of scope for MED-101)

These are known issues already flagged in the file headers. They are separate migration tickets and were left alone so this fix stays minimal:

- PHP 4-style constructor `PatientManager()` (removed in PHP 8.0).
- `each()` loop in `searchPatients()` (removed in PHP 8.0).
- Dynamic property `$this->last_query` (deprecated in PHP 8.2).
- `mysql_*` extension in `config/db.php` (removed in PHP 7.0).
- Undefined-index reads of `$_GET['q']` / `$_GET['status']` in `public/patients.php`.
- PII logging of the full `$data` payload in `createPatient()` (and existing PII in `logs/app.log`).

**Note:** Because of the first four items, `PatientManager` cannot run on PHP 8.3 yet. The fixed status logic itself behaves the same on 5.6 and 8.3, but the "PHP 8.3" acceptance check can only be run end-to-end after those migration items are done.

- **Automated regression tests**: not added. You asked for a bug fix only with no new code. The test cases below are ready to be turned into PHPUnit tests in a follow-up.

---

## Verification Steps (for reviewer — not executed)

Log in as `admin_sunrise` (`tenant_id = 1`), then:

| # | Request                                 | Expected result                                  |
|---|-----------------------------------------|--------------------------------------------------|
| 1 | `patients.php?q=Chua`                   | 1 row: `MRN-1001` Daniel Chua                    |
| 2 | `patients.php?status=pending`           | 1 row: `MRN-1003` Raymond Koh                    |
| 3 | `patients.php?status=`                  | All tenant 1 patients (any status)               |
| 4 | `patients.php?status=0`                 | All tenant 1 patients (any status)               |
| 5 | `patients.php` (no params)              | All tenant 1 patients (any status)               |
| 6 | `patients.php?q=MRN-2001`               | 0 rows (tenant 2 MRN must not be visible)        |
| 7 | `patients.php?q=Chua&status=pending`    | Only tenant 1 pending patients matching "Chua"   |

Every row on the page must show `Tenant = 1`.

Optional SQL check (you can read `$manager->last_query`):

```sql
-- Expected for test #7:
WHERE tenant_id = 1 AND (first_name LIKE '%Chua%' OR last_name LIKE '%Chua%' OR mrn = 'Chua') AND status = 'pending'
```
