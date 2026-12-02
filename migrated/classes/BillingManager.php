<?php

declare(strict_types=1);

/**
 * BillingManager — PHP 8.3 / PDO port of the legacy PHP 5.6 class.
 *
 * PHP 8.x compatibility changes:
 *  - PHP 4-style constructor `function BillingManager()` replaced by __construct().
 *    Since PHP 8.0 a method named after the class is no longer a constructor, so the
 *    legacy code left tenant_id unset and every query ran with "tenant_id = " (broken SQL).
 *  - `var $tenant_id` replaced by a typed, readonly, private property.
 *  - create_function() (removed in PHP 8.0) replaced by a typed closure using <=>.
 *  - mysql_num_rows() / mysql_fetch_assoc() (removed in PHP 7.0) replaced by the PDO
 *    layer in config/db.php.
 *  - count(null) (TypeError since PHP 8.0) guarded in countBillableItems().
 *  - dirname(__FILE__) replaced by __DIR__; array() replaced by [].
 *  - rand() replaced by random_int() for the payment reference suffix (same 100–999 range).
 *
 * CLAUDE.md / MED-103 changes:
 *  - Rule 1: every query is scoped to tenant_id. The patients JOIN also requires the
 *    patient to belong to the same tenant, so a cross-tenant patient_id can never
 *    expose another clinic's patient name or MRN.
 *  - Rule 3: all SQL uses prepared statements (db_execute / db_fetch_one / db_fetch_rows).
 *    recordPayment() runs SELECT ... FOR UPDATE + INSERT payments + UPDATE invoices in one
 *    transaction (db_transaction): a failure or deadlock rolls back the payment, so no
 *    orphaned payment rows (MED-103 reported behaviour 1).
 *  - MED-103 expected behaviour 2: amounts <= 0 or above the remaining balance
 *    (total_due - amount_paid) are rejected. Money is compared in integer cents.
 *  - Rule 2 / PCI DSS: the card number is never logged; only its last 4 digits are.
 *
 * Cache and queue (optional, injected; both default to null = disabled):
 *  - listInvoices() results are cached in Redis per tenant and status (config/redis.php).
 *  - recordPayment(), after the transaction commits, invalidates this tenant's invoice
 *    cache and publishes a "payment.recorded" event to RabbitMQ (config/rabbitmq.php).
 *    The event carries ids, amount, method and status only: no card data at all.
 *    It is published after commit, so a broker outage never rolls back a payment; the
 *    trade-off is that an event can be lost if the broker is down (see publish()).
 *
 * Not changed here: calculate_invoice_total() (GST before/after insurance needs Finance
 * confirmation, MED-103 expected behaviour 4), and no audit_logs row is written
 * (the legacy code never wrote one; adding it is a separate requirement).
 *
 * Errors: database failures are no longer swallowed. Methods throw PDOException
 * (a RuntimeException), and callers must catch it (public/billing.php does).
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/redis.php';
require_once __DIR__ . '/../config/rabbitmq.php';
require_once __DIR__ . '/../includes/helpers.php';

class BillingManager
{
    public function __construct(
        private readonly int $tenantId,
        private readonly ?RedisCache $cache = null,
        private readonly ?RabbitMqPublisher $queue = null,
    ) {
        if ($tenantId <= 0) {
            throw new InvalidArgumentException('A valid tenant id is required.');
        }
    }

    /**
     * Invoices for this tenant, highest total_due first.
     *
     * @return array<int, array<string, mixed>>
     * @throws PDOException
     */
    public function listInvoices(?string $status = null): array
    {
        $cacheKey = $this->cache?->tenantKey($this->tenantId, 'invoices', ['list', (string) $status]);
        if ($cacheKey !== null) {
            $cached = $this->cache?->get($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }
        }

        $sql = 'SELECT i.*, p.first_name, p.last_name, p.mrn '
             . 'FROM invoices i '
             . 'JOIN patients p ON p.id = i.patient_id AND p.tenant_id = i.tenant_id '
             . 'WHERE i.tenant_id = :tenant_id';
        $params = ['tenant_id' => $this->tenantId];

        if ($status !== null && $status !== '') {
            $sql .= ' AND i.status = :status';
            $params['status'] = $status;
        }

        $invoices = db_fetch_rows($sql, $params);

        // Same ordering as the legacy create_function() comparator: total_due descending.
        // pdo_mysql returns DECIMAL as a string, so compare as float.
        usort(
            $invoices,
            static fn (array $a, array $b): int => (float) $b['total_due'] <=> (float) $a['total_due']
        );

        if ($cacheKey !== null) {
            $this->cache?->set($cacheKey, $invoices);
        }

        return $invoices;
    }

    /**
     * Record a patient payment against an invoice.
     *
     * Returns ['error' => string] when the request is rejected (nothing is written), or
     * ['reference_no' => string, 'new_paid' => float, 'status' => 'paid'|'partial'].
     *
     * @return array{error: string}|array{reference_no: string, new_paid: float, status: string}
     * @throws PDOException when the transaction fails (it is rolled back first).
     */
    public function recordPayment(
        int $invoiceId,
        float $amount,
        string $paymentMethod,
        int $recordedBy,
        string $cardNumber = ''
    ): array {
        $amountCents = is_finite($amount) ? (int) round($amount * 100) : 0;
        if ($amountCents <= 0) {
            return ['error' => 'Payment amount must be greater than zero'];
        }

        $result = db_transaction(function () use ($invoiceId, $amountCents, $paymentMethod, $recordedBy): array {
            // Lock the invoice row so two concurrent payments cannot both pass the balance check.
            $invoice = db_fetch_one(
                'SELECT id, total_due, amount_paid FROM invoices '
                . 'WHERE id = :id AND tenant_id = :tenant_id LIMIT 1 FOR UPDATE',
                ['id' => $invoiceId, 'tenant_id' => $this->tenantId]
            );
            if ($invoice === null) {
                return ['error' => 'Invoice not found'];
            }

            $dueCents     = (int) round((float) $invoice['total_due'] * 100);
            $paidCents    = (int) round((float) $invoice['amount_paid'] * 100);
            $balanceCents = $dueCents - $paidCents;

            if ($amountCents > $balanceCents) {
                return ['error' => 'Payment exceeds remaining balance of $' . self::centsToDecimal(max(0, $balanceCents))];
            }

            $ref = 'PAY-' . date('YmdHis') . '-' . random_int(100, 999);

            db_execute(
                'INSERT INTO payments (tenant_id, invoice_id, amount, payment_method, reference_no, recorded_by) '
                . 'VALUES (:tenant_id, :invoice_id, :amount, :payment_method, :reference_no, :recorded_by)',
                [
                    'tenant_id'      => $this->tenantId,
                    'invoice_id'     => $invoiceId,
                    'amount'         => self::centsToDecimal($amountCents),
                    'payment_method' => $paymentMethod,
                    'reference_no'   => $ref,
                    'recorded_by'    => $recordedBy,
                ]
            );

            $newPaidCents = $paidCents + $amountCents;
            $newStatus    = $newPaidCents >= $dueCents ? 'paid' : 'partial';

            // Only fixed SQL fragments are chosen here; no input is interpolated.
            $paidAtSql = $newStatus === 'paid' ? 'NOW()' : 'NULL';
            $updated = db_execute(
                'UPDATE invoices SET amount_paid = :amount_paid, status = :status, paid_at = ' . $paidAtSql . ' '
                . 'WHERE id = :id AND tenant_id = :tenant_id',
                [
                    'amount_paid' => self::centsToDecimal($newPaidCents),
                    'status'      => $newStatus,
                    'id'          => $invoiceId,
                    'tenant_id'   => $this->tenantId,
                ]
            );
            if ($updated->rowCount() !== 1) {
                // Rolls back the payment insert: never leave an orphaned payment (MED-103).
                throw new RuntimeException('Invoice update did not apply.');
            }

            return [
                'reference_no' => $ref,
                'new_paid'     => $newPaidCents / 100,
                'status'       => $newStatus,
            ];
        });

        if (!isset($result['error'])) {
            // PCI DSS: never log the card number; the last 4 digits only.
            log_crm_event('info', 'Payment recorded', [
                'invoice_id'   => $invoiceId,
                'reference_no' => $result['reference_no'],
                'amount'       => $amountCents / 100,
                'method'       => $paymentMethod,
                'card_last4'   => self::cardLast4($cardNumber),
            ]);

            // Committed: drop this tenant's cached invoice lists, then notify consumers.
            $this->cache?->invalidateTenant($this->tenantId, 'invoices');
            $this->queue?->publish('payment.recorded', [
                'tenant_id'    => $this->tenantId,
                'invoice_id'   => $invoiceId,
                'reference_no' => $result['reference_no'],
                'amount'       => self::centsToDecimal($amountCents),
                'method'       => $paymentMethod,
                'status'       => $result['status'],
                'recorded_by'  => $recordedBy,
            ]);
        }

        return $result;
    }

    /**
     * Count line items. Null counts as zero (legacy PHP 5 count(null) returned 0;
     * PHP 8 throws a TypeError).
     *
     * @param array<mixed>|Countable|null $items
     */
    public function countBillableItems(array|Countable|null $items = null): int
    {
        return $items === null ? 0 : count($items);
    }

    /** Format integer cents as a DECIMAL(10,2) string, e.g. 12345 -> "123.45". */
    private static function centsToDecimal(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    /** Last 4 digits of a card number (masked input like "****1234" works too), or null. */
    private static function cardLast4(string $cardNumber): ?string
    {
        $digits = preg_replace('/\D+/', '', $cardNumber) ?? '';

        return strlen($digits) >= 4 ? substr($digits, -4) : null;
    }
}
