<?php

declare(strict_types=1);

/**
 * ReportService — clinic revenue and doctor utilization report for one tenant.
 *
 * Same query and aggregation as public/reports.php, moved into a class so the API gateway
 * (routes/api.php) can use it. public/reports.php is not changed.
 *
 *  - Rule 1: every joined tenant table is scoped to the invoice's tenant.
 *  - Rule 3: prepared statement (config/db.php).
 *  - Voided invoices are skipped; doctors are sorted by amount billed, highest first.
 */

require_once __DIR__ . '/../config/db.php';

class ReportService
{
    public function __construct(private readonly int $tenantId)
    {
        if ($tenantId <= 0) {
            throw new InvalidArgumentException('A valid tenant id is required.');
        }
    }

    /**
     * True for a real Y-m-d calendar date.
     */
    public static function isValidDate(string $value): bool
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value;
    }

    /**
     * Revenue by doctor. The date filter applies only when both dates are given (as in the page).
     *
     * @return array{
     *     doctors: list<array{doctor: string, billed: float, collected: float, invoices: list<string>}>,
     *     total_billed: float,
     *     total_collected: float,
     *     outstanding: float
     * }
     * @throws PDOException
     */
    public function revenueByDoctor(string $from = '', string $to = ''): array
    {
        $sql = 'SELECT i.invoice_no, i.status, i.total_due, i.amount_paid, i.issued_date, '
             . 'p.mrn, p.first_name, p.last_name, u.full_name AS doctor_name '
             . 'FROM invoices i '
             . 'JOIN patients p ON p.id = i.patient_id AND p.tenant_id = i.tenant_id '
             . 'LEFT JOIN appointments a ON a.id = i.appointment_id AND a.tenant_id = i.tenant_id '
             . 'LEFT JOIN users u ON u.id = a.doctor_id AND u.tenant_id = i.tenant_id '
             . 'WHERE i.tenant_id = :tenant_id';
        $params = ['tenant_id' => $this->tenantId];

        if ($from !== '' && $to !== '') {
            $sql .= ' AND i.issued_date BETWEEN :date_from AND :date_to';
            $params['date_from'] = $from;
            $params['date_to']   = $to;
        }
        $sql .= ' ORDER BY i.issued_date DESC';

        $byDoctor  = [];
        $billed    = 0.0;
        $collected = 0.0;

        foreach (db_fetch_rows($sql, $params) as $row) {
            if (!in_array($row['status'], ['paid', 'partial', 'unpaid'], true)) {
                continue; // 'void' (and any unknown status) is not revenue
            }

            $doctor = !empty($row['doctor_name']) ? (string) $row['doctor_name'] : 'Unassigned';
            $byDoctor[$doctor] ??= ['doctor' => $doctor, 'billed' => 0.0, 'collected' => 0.0, 'invoices' => []];

            // DECIMAL columns arrive as strings from pdo_mysql.
            $byDoctor[$doctor]['billed']     += (float) $row['total_due'];
            $byDoctor[$doctor]['collected']  += (float) $row['amount_paid'];
            $byDoctor[$doctor]['invoices'][]  = (string) $row['invoice_no'];
            $billed    += (float) $row['total_due'];
            $collected += (float) $row['amount_paid'];
        }

        $doctors = array_values($byDoctor);
        usort($doctors, static fn (array $a, array $b): int => $b['billed'] <=> $a['billed']);

        return [
            'doctors'         => $doctors,
            'total_billed'    => round($billed, 2),
            'total_collected' => round($collected, 2),
            'outstanding'     => round($billed - $collected, 2),
        ];
    }
}
