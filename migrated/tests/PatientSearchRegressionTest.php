<?php

declare(strict_types=1);

namespace MedCare\Tests;

use PDO;
use PatientManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * MED-101 regression tests: patient search tenant leak + "pending" status filter.
 * Ticket: tickets/MED-101_bug_patient_search_tenant_leak.md
 *
 * Runs against the ISOLATED database named by DB_NAME_MIGRATED in migrated/.env
 * (medcare_php8_XX). tests/bootstrap.php refuses any other database and root.
 *
 * Required fixtures: database/schema_php8_tables.sql + database/seed_php8_tables.sql
 *   tenant 1: MRN-1001 Chua (active), MRN-1002 (active), MRN-1003 Koh (pending), MRN-1004 (inactive)
 *   tenant 2: MRN-2001 Chua (active), MRN-2002 (pending)
 *
 * PII rule (CLAUDE.md #2): assertions compare MRN/status lists only, so a failure
 * diff never prints national_id, phone, email or address.
 *
 * Sections:
 *   A. Reproduction — proves the defect exists at the SQL / PHP-semantics level.
 *      These PASS today; they document the bug and must keep passing.
 *   B. Contract     — the MED-101 acceptance criteria against PatientManager.
 *      These FAIL until PatientManager is migrated to PDO + __construct and the
 *      WHERE clause / status comparison are fixed (red -> green).
 */
#[CoversClass(PatientManager::class)]
#[Group('integration')]
#[Group('MED-101')]
final class PatientSearchRegressionTest extends TestCase
{
    private const TENANT_SUNRISE    = 1;
    private const TENANT_HARBORVIEW = 2;

    private const ALL_TENANT_1_MRNS = ['MRN-1001', 'MRN-1002', 'MRN-1003', 'MRN-1004'];

    private static ?PDO $pdo = null;

    public static function setUpBeforeClass(): void
    {
        $dbName = (string) getenv('DB_NAME_MIGRATED');
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            (string) getenv('DB_HOST'),
            (string) (getenv('DB_PORT') ?: '3306'),
            $dbName,
        );

        self::$pdo = new PDO($dsn, (string) getenv('DB_USER'), (string) getenv('DB_PASS'), [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);

        // Defence in depth: confirm the live connection is the isolated DB.
        $current = (string) self::$pdo->query('SELECT DATABASE()')->fetchColumn();
        if (preg_match('/^medcare_php8_/', $current) !== 1) {
            throw new \RuntimeException('Connected to a non-isolated database; aborting.');
        }
    }

    protected function setUp(): void
    {
        $stmt = self::pdo()->prepare(
            'SELECT tenant_id, mrn, status FROM patients WHERE mrn IN (?, ?, ?) ORDER BY mrn'
        );
        $stmt->execute(['MRN-1001', 'MRN-1003', 'MRN-2001']);
        $fixtures = $stmt->fetchAll();

        $expected = [
            ['tenant_id' => 1, 'mrn' => 'MRN-1001', 'status' => 'active'],
            ['tenant_id' => 1, 'mrn' => 'MRN-1003', 'status' => 'pending'],
            ['tenant_id' => 2, 'mrn' => 'MRN-2001', 'status' => 'active'],
        ];
        if ($fixtures != $expected) {
            self::markTestSkipped('MED-101 fixtures missing/altered: load database/seed_php8_tables.sql into the isolated DB.');
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::$pdo = null;
    }

    // ------------------------------------------------------------------
    // A. Reproduction (expected to PASS — documents the defect)
    // ------------------------------------------------------------------

    /**
     * Reproduces classes/PatientManager.php:38 — unparenthesised OR lets the
     * last_name / mrn branches bypass tenant_id. Same SQL shape, bound params.
     */
    public function testLegacyWhereClauseShapeLeaksAcrossTenants(): void
    {
        $stmt = self::pdo()->prepare(
            'SELECT tenant_id, mrn FROM patients'
            . ' WHERE tenant_id = ? AND first_name LIKE ? OR last_name LIKE ? OR mrn = ?'
            . ' ORDER BY mrn'
        );
        $stmt->execute([self::TENANT_SUNRISE, '%Chua%', '%Chua%', 'Chua']);
        $rows = $stmt->fetchAll();

        self::assertSame(['MRN-1001', 'MRN-2001'], array_column($rows, 'mrn'));
        self::assertContains(self::TENANT_HARBORVIEW, array_map('intval', array_column($rows, 'tenant_id')),
            'Reproduction expected a cross-tenant row (MRN-2001, tenant 2).');
    }

    /** The corrected clause shape that the fix must use. */
    public function testParenthesisedWhereClauseShapeIsTenantScoped(): void
    {
        $stmt = self::pdo()->prepare(
            'SELECT tenant_id, mrn FROM patients'
            . ' WHERE tenant_id = ? AND (first_name LIKE ? OR last_name LIKE ? OR mrn = ?)'
            . ' ORDER BY mrn'
        );
        $stmt->execute([self::TENANT_SUNRISE, '%Chua%', '%Chua%', 'Chua']);

        self::assertSame(['MRN-1001'], array_column($stmt->fetchAll(), 'mrn'));
    }

    /**
     * Reproduces classes/PatientManager.php:45 — `$status != '' && $status != 0`.
     * Values asserted are PHP 8.x results (string<->int comparison changed in 8.0).
     * On PHP 5.6 'pending'/'active' compared equal to 0, so the filter was skipped.
     *
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function legacyStatusGuardProvider(): array
    {
        return [
            "'' (all statuses)"  => ['', false],
            "'0' (all statuses)" => ['0', false],
            "'pending'"          => ['pending', true],  // PHP 5.6: false (bug)
            "'active'"           => ['active', true],   // PHP 5.6: false (bug)
        ];
    }

    #[DataProvider('legacyStatusGuardProvider')]
    public function testLegacyStatusGuardSemanticsOnPhp8(string $status, bool $filterAppliedOnPhp8): void
    {
        // Exact legacy expression, evaluated under this PHP version.
        $legacyGuard = ($status != '' && $status != 0);

        self::assertSame($filterAppliedOnPhp8, $legacyGuard);
    }

    // ------------------------------------------------------------------
    // B. Contract — MED-101 acceptance criteria (RED until fixed)
    // ------------------------------------------------------------------

    public function testKeywordSearchReturnsOnlyOwnTenantPatient(): void
    {
        // AC1: searching "Chua" as tenant 1 returns only MRN-1001.
        self::assertSame(['MRN-1001'], $this->searchMrns(self::TENANT_SUNRISE, 'Chua'));
    }

    public function testKeywordSearchFromOtherTenantSeesOnlyItsOwnPatient(): void
    {
        self::assertSame(['MRN-2001'], $this->searchMrns(self::TENANT_HARBORVIEW, 'Chua'));
    }

    public function testExactMrnOfAnotherTenantIsNotReturned(): void
    {
        // The `OR mrn = ?` branch must also be tenant-scoped.
        self::assertSame([], $this->searchMrns(self::TENANT_SUNRISE, 'MRN-2001'));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function crossTenantProbeProvider(): array
    {
        return [
            'last name match only'    => ['Chua', ''],
            'last name + status'      => ['Chua', 'active'],
            'first name of tenant 2'  => ['Liam', ''],
            'first name of tenant 2b' => ['Farah', 'pending'],
            'mrn of tenant 2'         => ['MRN-2002', ''],
            'wildcard-ish keyword'    => ['%', ''],
            'sql-injection probe'     => ["' OR '1'='1", ''],
        ];
    }

    #[DataProvider('crossTenantProbeProvider')]
    public function testNoKeywordOrStatusCombinationLeaksOtherTenants(string $keyword, string $status): void
    {
        $rows = $this->search(self::TENANT_SUNRISE, $keyword, $status);

        $foreign = array_values(array_filter(
            $rows,
            static fn (array $r): bool => (int) $r['tenant_id'] !== self::TENANT_SUNRISE,
        ));
        self::assertSame([], array_column($foreign, 'mrn'), 'Cross-tenant patient(s) returned');
    }

    public function testPendingStatusFilterReturnsOnlyPendingPatients(): void
    {
        // AC2: status=pending as tenant 1 returns only MRN-1003.
        self::assertSame(['MRN-1003'], $this->searchMrns(self::TENANT_SUNRISE, '', 'pending'));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function allStatusesProvider(): array
    {
        return [
            'empty string (default)' => [''],
            "legacy bookmark '0'"    => ['0'],
        ];
    }

    #[DataProvider('allStatusesProvider')]
    public function testEmptyOrZeroStatusReturnsAllStatusesForTenant(string $status): void
    {
        // Expected behaviour #3: '' and '0' keep meaning "all statuses".
        $mrns = $this->searchMrns(self::TENANT_SUNRISE, '', $status);
        sort($mrns);

        self::assertSame(self::ALL_TENANT_1_MRNS, $mrns);
    }

    public function testActiveStatusFilterExcludesPendingAndInactive(): void
    {
        $rows = $this->search(self::TENANT_SUNRISE, '', 'active');

        self::assertSame(['active'], array_values(array_unique(array_column($rows, 'status'))));
        self::assertNotContains('MRN-1003', array_column($rows, 'mrn'));
        self::assertNotContains('MRN-1004', array_column($rows, 'mrn'));
    }

    public function testKeywordAndPendingStatusCombineWithAnd(): void
    {
        // Daniel Chua is active, so "Chua" + pending must be empty for tenant 1.
        self::assertSame([], $this->searchMrns(self::TENANT_SUNRISE, 'Chua', 'pending'));
    }

    public function testResultsKeepFullNameAndOrdering(): void
    {
        $rows = $this->search(self::TENANT_SUNRISE, 'Chua');

        self::assertCount(1, $rows);
        self::assertSame('Daniel Chua', $rows[0]['full_name']);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private static function pdo(): PDO
    {
        return self::$pdo ?? throw new \LogicException('PDO not initialised');
    }

    /**
     * Single seam for constructing the system under test.
     *
     * ASSUMPTION (not yet decided in the codebase): the PHP 8.3 PatientManager
     * takes an injected PDO, i.e. `__construct(PDO $pdo, int $tenantId)`.
     * If the agreed signature differs, change ONLY this method.
     *
     * Against today's legacy class this errors (no __construct, mysql_* removed),
     * which is the expected red state for section B.
     */
    private function newManager(int $tenantId): PatientManager
    {
        return new PatientManager(self::pdo(), $tenantId);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function search(int $tenantId, string $keyword = '', string $status = ''): array
    {
        return $this->newManager($tenantId)->searchPatients($keyword, $status);
    }

    /**
     * @return list<string> MRNs only, in returned order (PII-safe for failure output).
     */
    private function searchMrns(int $tenantId, string $keyword = '', string $status = ''): array
    {
        return array_column($this->search($tenantId, $keyword, $status), 'mrn');
    }
}
