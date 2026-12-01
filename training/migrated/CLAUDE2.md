# MedCare CRM — Claude Project Instructions (v2)

References (read these before making changes):
- @../docs/architecture.md — legacy layout, entry points, compliance boundaries
- @../docs/coding-standards.md — PHP 8.3 target standards

---

## 1. Legacy Baseline vs. Migration Target

| | Legacy baseline | Migration target |
|---|---|---|
| App version | MedCare CRM `v5.7.2-legacy` | MedCare CRM (PHP 8 migration) |
| Runtime | **PHP 5.6** (`docker/Dockerfile.php56`, container `medcare_php56`, port `8056`) | **PHP 8.3** (`docker/Dockerfile.php83`, container `medcare_php83`, port `8083`) |
| Database | MySQL 5.7, schema **`medcare_legacy_XX`** (`DB_NAME`) | schema **`medcare_php8_XX`** (`DB_NAME_MIGRATED`) |
| DB access | `mysql_*` via global `$db_conn` (`config/db.php`) | **PDO** with `ERRMODE_EXCEPTION`, `EMULATE_PREPARES => false`, parameterised queries only |
| Auth | `md5()` (`includes/auth.php`) | `password_hash()` / `password_verify()` |
| Validation | `ereg()` / `eregi()` (`includes/helpers.php`) | `preg_match()` |
| Encryption | `mcrypt` | `openssl_*` / `sodium_*` |
| Strictness | none | `declare(strict_types=1);` on every new or refactored class |

- `XX` is the trainee's two-digit number (`01`–`20`). Always work against **your own** `medcare_legacy_XX` / `medcare_php8_XX` pair — never another trainee's schema.
- Treat the legacy code as the **behavioural baseline**: a migrated feature must produce the same results as legacy for the same tenant and input, except where legacy behaviour is a documented bug or security flaw.

### Database account rules
- Connect only as **`traineeXX`**. **Never** use `root` or any admin/superuser account — not in code, `.env`, docker config, scripts, tests, or suggested commands.
- If an operation appears to need elevated privileges (e.g. `CREATE USER`, `GRANT`, cross-schema access), stop and ask; do not work around it.
- Credentials come from `.env` only. Never read, echo, or paste `.env` values or `database/trainees_credentials.csv` contents into chat, code, or commits.

---

## 2. Multi-Tenant Data Isolation (Invariant)

Every query touching `patients`, `appointments`, `invoices`, `payments`, or `audit_logs` **MUST** be scoped to the authenticated tenant. No exceptions.

- Repository/service methods take an explicit `int $tenantId` parameter. Never read `$_SESSION['tenant_id']` inside a repository; resolve it once at the entry point via `current_tenant_id()`.
- Bind it as a parameter: `WHERE tenant_id = :tenant_id` — never interpolated.
- Wrap any `OR` in parentheses so it cannot escape the tenant filter:
  ```sql
  -- WRONG: leaks other tenants' rows
  WHERE tenant_id = :tenant_id AND name LIKE :q OR national_id = :nid
  -- RIGHT
  WHERE tenant_id = :tenant_id AND (name LIKE :q OR national_id = :nid)
  ```
- `UPDATE` / `DELETE` must include `tenant_id` in the `WHERE` clause, not just the primary key.
- `JOIN`s across tenant tables must match `tenant_id` on both sides (e.g. `i.tenant_id = p.tenant_id`).
- Lookups by ID (`findById`, `getInvoice`, etc.) must also filter by `tenant_id` — an ID from user input is not proof of ownership.
- Reports and CSV exports (`public/reports.php`) are tenant-scoped too.
- Every bug fix or refactor touching these tables needs a PHPUnit test proving tenant A cannot read or modify tenant B's rows.

---

## 3. PCI DSS & PII Redaction Rules

**Never include raw card numbers (PAN) or `national_id` in logs, prompts, test output, fixtures, commit messages, or chat responses.**

Sensitive fields: `national_id`, date of birth, clinical notes, `email`, `phone`, card number / PAN, CVV, card expiry.

- **Logging**: redact before writing. Card numbers → last 4 only (`**** **** **** 1234`). `national_id` → fully masked or last 4 (`********1234`). `email` / `phone` → masked (`j***@***.com`, `***-***-1234`). CVV is never stored or logged in any form.
- Fix any logger call that dumps raw `$_POST`, `$_REQUEST`, full row arrays, or exception messages containing PII. Log IDs (`patient_id`, `invoice_id`, `tenant_id`) instead of values.
- **Prompts / AI context**: do not copy real patient records, seed rows with real-looking identifiers, log contents, or DB query results containing PII into prompts, embeddings, or chat. When quoting code or logs, replace sensitive values with placeholders such as `<NATIONAL_ID>` or `<CARD_LAST4>`.
- **Tests & fixtures**: use obviously synthetic data (e.g. test PAN `4111111111111111` only inside test fixtures, never in logs; `national_id` like `000000-00-0000`).
- If you find PII or card data already exposed (in `logs/`, code, fixtures, etc.), report the `file:line` and the field type — **do not reproduce the value**.

---

## 4. Verification Rules for Claude

### Cite evidence
- Every finding cites an exact `file:line` (or `file:start-end`), e.g. `classes/PatientManager.php:42`.
- Open and read the file before citing it. Do not cite line numbers from memory or from these docs alone.

### Separate certainty levels
Structure reviews and analyses under these headings:
- **Confirmed Findings** — verified by reading the code at the cited line, or by running something and observing the output.
- **Hypotheses** — plausible but not verified (e.g. "might be reachable from `public/billing.php`"). State what would confirm or rule it out.
- **Missing Requirements / Open Questions** — anything the docs or code do not answer.

Never present a hypothesis as a confirmed finding.

### Tests and tooling
- **Never claim tests, linting, or static analysis passed unless you ran them in this session and observed the output.** Include the command and the relevant output (pass/fail counts).
- If you could not run something (missing dependency, no DB access, container down), say so plainly, e.g. "Not run: PHPUnit not installed in `medcare_php83`."
- If a test fails, report the failure output; do not hide or weaken the test to make it pass.

### Change discipline
- Keep PHP 8.3 compatibility fixes separate from structural refactors (separate commits/PRs).
- Payment recording (`payments` insert + `invoices` update) must run in one transaction: `beginTransaction()` / `commit()` / `rollBack()`.
- Never interpolate variables into SQL.
