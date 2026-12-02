<?php

declare(strict_types=1);

/**
 * PatientManager — PHP 8.3 / PDO port of the legacy PHP 5.6 class.
 *
 * PHP 8.x compatibility changes:
 *  - PHP 4-style constructor PatientManager() (removed in PHP 8.0) -> __construct().
 *  - `var $tenant_id` -> typed, readonly, promoted property.
 *  - Undeclared dynamic property $this->last_query (deprecated in PHP 8.2)
 *    -> declared `private ?string $lastQuery`, exposed through getLastQuery().
 *  - each() loop (removed in PHP 8.0) -> foreach.
 *  - mysql_* calls (removed in PHP 7.0) -> injected PDO with prepared statements.
 *
 * Bug fixes:
 *  - MED-101 BUG 1: the keyword OR conditions are grouped in parentheses, so tenant_id
 *    always applies (no cross-tenant results).
 *  - MED-101 BUG 2: status uses strict string comparison. '' / '0' / null mean
 *    "all statuses"; any other value filters. Same result on PHP 5.6 and PHP 8.x.
 *  - CLAUDE.md rule 2: createPatient() no longer logs the raw request payload
 *    (national_id, address, phone, email...).
 *
 * Cache and queue (optional, injected; both default to null = disabled):
 *  - searchPatients() results are cached in Redis per tenant (config/redis.php), keyed by
 *    a hash of keyword + status. A DB error result is never cached.
 *  - createPatient() invalidates this tenant's patient cache and publishes a
 *    "patient.created" event to RabbitMQ (config/rabbitmq.php) with ids only, no PII.
 *  - getPatientById() is not cached: SELECT * includes national_id, which is kept out
 *    of the cache.
 *
 * Business logic kept as before: the same columns, ordering and full_name field;
 * '' / '0' status meaning "all"; LIKE wildcards in the keyword are not escaped;
 * '0000-00-00' as the DOB when none is given; new patients are 'active'; DB errors
 * come back as [] / null / ['error' => ...] instead of exceptions.
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/redis.php';
require_once __DIR__ . '/../config/rabbitmq.php';
require_once __DIR__ . '/../includes/helpers.php';

class PatientManager
{
    /** Last SQL statement run (placeholders only, never bound values / PII). */
    private ?string $lastQuery = null;

    public function __construct(
        private readonly PDO $pdo,
        private readonly int $tenantId,
        private readonly ?RedisCache $cache = null,
        private readonly ?RabbitMqPublisher $queue = null,
    ) {
    }

    public function getTenantId(): int
    {
        return $this->tenantId;
    }

    public function getLastQuery(): ?string
    {
        return $this->lastQuery;
    }

    /**
     * Search this tenant's patients by keyword (first name, last name or exact MRN)
     * and an optional status.
     *
     * @return list<array<string, mixed>> rows with an added 'full_name' key
     */
    public function searchPatients(?string $keyword = '', ?string $status = ''): array
    {
        $keyword = (string) $keyword;
        $status  = (string) $status;

        // Tenant-scoped key; the keyword (may be a patient name) is hashed, not stored.
        $cacheKey = $this->cache?->tenantKey($this->tenantId, 'patients', ['search', $keyword, $status]);
        if ($cacheKey !== null) {
            $cached = $this->cache?->get($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }
        }

        $sql = 'SELECT id, tenant_id, mrn, first_name, last_name, dob, gender, phone, email, insurance_provider, status'
             . ' FROM patients'
             . ' WHERE tenant_id = :tenant_id';
        $params = [':tenant_id' => $this->tenantId];

        if ($keyword !== '') {
            // MED-101 FIX: parentheses keep every OR branch inside the tenant scope.
            // Native prepares do not allow a placeholder to be reused, so each branch has its own.
            $sql .= ' AND (first_name LIKE :kw_first OR last_name LIKE :kw_last OR mrn = :kw_mrn)';
            $params[':kw_first'] = '%' . $keyword . '%';
            $params[':kw_last']  = '%' . $keyword . '%';
            $params[':kw_mrn']   = $keyword;
        }

        // MED-101 FIX: strict comparison. '' and '0' (legacy bookmarks) mean "all statuses".
        if ($status !== '' && $status !== '0') {
            $sql .= ' AND status = :status';
            $params[':status'] = $status;
        }

        $sql .= ' ORDER BY last_name ASC, first_name ASC';

        $rows = $this->fetchAll($sql, $params);
        if ($rows === null) {
            return [];
        }

        $formatted = [];
        foreach ($rows as $patient) {
            $patient['full_name'] = $patient['first_name'] . ' ' . $patient['last_name'];
            $formatted[] = $patient;
        }

        if ($cacheKey !== null) {
            $this->cache?->set($cacheKey, $formatted);
        }

        return $formatted;
    }

    /**
     * @return array<string, mixed>|null the patient, or null if it is not in this tenant
     */
    public function getPatientById(int $patientId): ?array
    {
        $sql = 'SELECT * FROM patients WHERE id = :id AND tenant_id = :tenant_id LIMIT 1';

        $rows = $this->fetchAll($sql, [
            ':id'        => $patientId,
            ':tenant_id' => $this->tenantId,
        ]);

        return ($rows !== null && count($rows) === 1) ? $rows[0] : null;
    }

    /**
     * @param array<string, mixed> $data raw form input (e.g. $_POST)
     * @return array{id: int}|array{error: string}
     */
    public function createPatient(array $data): array
    {
        $mrn        = sanitize_input(self::field($data, 'mrn'));
        $firstName  = sanitize_input(self::field($data, 'first_name'));
        $lastName   = sanitize_input(self::field($data, 'last_name'));
        $dobInput   = self::field($data, 'dob');
        $dob        = $dobInput !== '' && $dobInput !== '0' ? $dobInput : '0000-00-00'; // legacy !empty()
        $gender     = self::field($data, 'gender');
        $nationalId = sanitize_input(self::field($data, 'national_id'));
        $phone      = sanitize_input(self::field($data, 'phone'));
        $email      = sanitize_input(self::field($data, 'email'));
        $address    = sanitize_input(self::field($data, 'address'));
        $insurance  = sanitize_input(self::field($data, 'insurance_provider'));
        $policyNo   = sanitize_input(self::field($data, 'insurance_policy_no'));

        if ($email !== '' && !validate_email_legacy($email)) {
            return ['error' => 'Invalid email format'];
        }
        if ($phone !== '' && !validate_phone_legacy($phone)) {
            return ['error' => 'Invalid phone format'];
        }

        $sql = 'INSERT INTO patients'
             . ' (tenant_id, mrn, first_name, last_name, dob, gender, national_id, phone, email, address,'
             . ' insurance_provider, insurance_policy_no, status)'
             . ' VALUES (:tenant_id, :mrn, :first_name, :last_name, :dob, :gender, :national_id, :phone, :email,'
             . ' :address, :insurance_provider, :insurance_policy_no, :status)';

        $params = [
            ':tenant_id'           => $this->tenantId,
            ':mrn'                 => $mrn,
            ':first_name'          => $firstName,
            ':last_name'           => $lastName,
            ':dob'                 => $dob,
            ':gender'              => $gender,
            ':national_id'         => $nationalId,
            ':phone'               => $phone,
            ':email'               => $email,
            ':address'             => $address,
            ':insurance_provider'  => $insurance,
            ':insurance_policy_no' => $policyNo,
            ':status'              => 'active',
        ];

        if ($this->execute($sql, $params) === null) {
            return ['error' => 'Failed to create patient'];
        }

        $newId = (int) $this->pdo->lastInsertId();

        // PII FIX: the legacy code logged the whole $data payload (national_id, address,
        // phone, email). Log identifiers only.
        log_crm_event('info', 'Patient created', [
            'patient_id' => $newId,
            'tenant_id'  => $this->tenantId,
        ]);

        // New row: drop this tenant's cached search results, then notify consumers.
        $this->cache?->invalidateTenant($this->tenantId, 'patients');
        $this->queue?->publish('patient.created', [
            'tenant_id'  => $this->tenantId,
            'patient_id' => $newId,
        ]);

        return ['id' => $newId];
    }

    /* ---------------------------------------------------------------------
     * Internals
     * ------------------------------------------------------------------- */

    /**
     * Prepare, bind and run a statement. Returns null on a database error, which is
     * logged without SQL values (the legacy layer returned false and carried on).
     *
     * @param array<string, scalar|null> $params
     */
    private function execute(string $sql, array $params): ?PDOStatement
    {
        $this->lastQuery = $sql;

        try {
            $stmt = $this->pdo->prepare($sql);
            foreach ($params as $name => $value) {
                $stmt->bindValue($name, $value, match (true) {
                    is_int($value)  => PDO::PARAM_INT,
                    is_bool($value) => PDO::PARAM_BOOL,
                    $value === null => PDO::PARAM_NULL,
                    default         => PDO::PARAM_STR,
                });
            }
            $stmt->execute();

            return $stmt;
        } catch (PDOException $e) {
            $driverCode = isset($e->errorInfo[1]) ? (string) $e->errorInfo[1] : 'n/a';
            error_log(sprintf(
                '[DB ERROR] PatientManager SQLSTATE %s (driver %s) | sql_sha1=%s',
                (string) $e->getCode(),
                $driverCode,
                sha1($sql),
            ));

            return null;
        }
    }

    /**
     * @param array<string, scalar|null> $params
     * @return list<array<string, mixed>>|null null on a database error
     */
    private function fetchAll(string $sql, array $params): ?array
    {
        $stmt = $this->execute($sql, $params);

        return $stmt?->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Read a form field as a string. A missing key gives '' (as the legacy code did,
     * without the PHP 8 "Undefined array key" warning). A non-scalar value (e.g. an
     * array posted as name[]=x) also gives '' instead of a TypeError.
     *
     * @param array<string, mixed> $data
     */
    private static function field(array $data, string $key): string
    {
        $value = $data[$key] ?? '';

        return is_scalar($value) ? (string) $value : '';
    }
}
