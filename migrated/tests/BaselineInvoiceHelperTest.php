<?php

declare(strict_types=1);

namespace MedCare\Tests;

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/includes/helpers.php';

/**
 * Baseline (characterization / golden-master) tests for calculate_invoice_total()
 * in includes/helpers.php:56.
 *
 * PURPOSE: pin the CURRENT legacy behaviour before the PHP 8.3 compatibility
 * changes, so the compatibility commit can prove it changed nothing financially.
 * These tests intentionally assert the legacy formula — including the MED-103
 * defects — and must NOT be "fixed" in the PHP 8.3 compatibility commit.
 *
 * Legacy formula (helpers.php:57-60):
 *   discount  = subtotal * discount% / 100
 *   after     = subtotal - discount
 *   tax       = round(after * tax_rate, 2)              <- GST BEFORE insurance
 *   total_due = round(after - insurance + tax, 2)       <- no negative guard
 *
 * OPEN QUESTION (MED-103, expected behaviour #4): Finance must confirm whether
 * GST applies before or after insurance. Note that the seeded invoices in
 * database/seed_php8_tables.sql:36-39 (INV-2026-0001/0002/0004) were stored with
 * GST AFTER insurance, i.e. they disagree with this function. When Finance
 * answers, the business-rule change ships in its own commit and the
 * "MED-103 defect" cases below are updated deliberately in that commit.
 */
#[CoversFunction('calculate_invoice_total')]
#[Group('baseline')]
#[Group('MED-103')]
final class BaselineInvoiceHelperTest extends TestCase
{
    private const DELTA = 0.0001;

    /**
     * @return array<string, array{0: float, 1: float, 2: float, 3: array<string, float>}>
     *         [discount_percent, subtotal, insurance_coverage, expected]
     */
    public static function legacyTotalsProvider(): array
    {
        return [
            // Inputs mirror seeded invoices; expected values are what the LEGACY code returns.
            'INV-2026-0001 inputs (10% disc, 20.00 insurance)' => [10.0, 80.0, 20.0, [
                'subtotal' => 80.00, 'discount_amount' => 8.00, 'insurance_coverage' => 20.00,
                'tax_amount' => 6.48, 'total_due' => 58.48, // seed stores 4.68 / 56.68
            ]],
            'INV-2026-0002 inputs (no disc, 30.00 insurance)' => [0.0, 60.0, 30.0, [
                'subtotal' => 60.00, 'discount_amount' => 0.00, 'insurance_coverage' => 30.00,
                'tax_amount' => 5.40, 'total_due' => 35.40, // seed stores 2.70 / 32.70
            ]],
            'INV-2026-0003 inputs (5% disc, no insurance)' => [5.0, 95.0, 0.0, [
                'subtotal' => 95.00, 'discount_amount' => 4.75, 'insurance_coverage' => 0.00,
                'tax_amount' => 8.12, 'total_due' => 98.37, // matches seed (no insurance)
            ]],
            'INV-2026-0004 inputs (no disc, 50.00 insurance)' => [0.0, 110.0, 50.0, [
                'subtotal' => 110.00, 'discount_amount' => 0.00, 'insurance_coverage' => 50.00,
                'tax_amount' => 9.90, 'total_due' => 69.90, // seed stores 5.40 / 65.40
            ]],
            'plain subtotal, no discount, no insurance' => [0.0, 100.0, 0.0, [
                'subtotal' => 100.00, 'discount_amount' => 0.00, 'insurance_coverage' => 0.00,
                'tax_amount' => 9.00, 'total_due' => 109.00,
            ]],
            '100% discount yields zero' => [100.0, 80.0, 0.0, [
                'subtotal' => 80.00, 'discount_amount' => 80.00, 'insurance_coverage' => 0.00,
                'tax_amount' => 0.00, 'total_due' => 0.00,
            ]],
            'MED-103 defect: insurance exceeds discounted subtotal -> negative total' => [0.0, 50.0, 100.0, [
                'subtotal' => 50.00, 'discount_amount' => 0.00, 'insurance_coverage' => 100.00,
                'tax_amount' => 4.50, 'total_due' => -45.50,
            ]],
        ];
    }

    /**
     * @param array<string, float> $expected
     */
    #[DataProvider('legacyTotalsProvider')]
    public function testLegacyInvoiceTotalsAreUnchanged(
        float $discountPercent,
        float $subtotal,
        float $insurance,
        array $expected,
    ): void {
        // All four arguments are passed positionally: since PHP 8.0 the optional
        // $discount_percent before required $subtotal is implicitly required.
        $actual = calculate_invoice_total($discountPercent, $subtotal, $insurance, TAX_RATE);

        self::assertSame(array_keys($expected), array_keys($actual), 'Result array shape changed');
        foreach ($expected as $key => $value) {
            self::assertEqualsWithDelta($value, $actual[$key], self::DELTA, "Mismatch on '{$key}'");
        }
    }

    public function testDefaultTaxRateIsNinePercentGst(): void
    {
        self::assertEqualsWithDelta(0.09, TAX_RATE, self::DELTA);

        $withDefault  = calculate_invoice_total(0, 100.0);
        $withExplicit = calculate_invoice_total(0, 100.0, 0, 0.09);

        self::assertEqualsWithDelta($withExplicit['total_due'], $withDefault['total_due'], self::DELTA);
    }

    public function testCustomTaxRateIsHonoured(): void
    {
        $actual = calculate_invoice_total(0, 100.0, 0, 0.07);

        self::assertEqualsWithDelta(7.00, $actual['tax_amount'], self::DELTA);
        self::assertEqualsWithDelta(107.00, $actual['total_due'], self::DELTA);
    }

    public function testTaxIsRoundedToTwoDecimalsBeforeTotal(): void
    {
        // 90.25 * 0.09 = 8.1225 -> 8.12; total uses the rounded tax.
        $actual = calculate_invoice_total(5, 95.0, 0);

        self::assertEqualsWithDelta(8.12, $actual['tax_amount'], self::DELTA);
        self::assertEqualsWithDelta(98.37, $actual['total_due'], self::DELTA);
    }

    /**
     * Pins the PHP 8 signature semantics so a refactor to
     * calculate_invoice_total(float $subtotal, float $discountPercent = 0.0, ...)
     * is a conscious, call-site-breaking change and not an accident.
     */
    public function testSignatureMakesDiscountPercentEffectivelyRequired(): void
    {
        $fn = new \ReflectionFunction('calculate_invoice_total');

        self::assertSame(4, $fn->getNumberOfParameters());
        self::assertSame(2, $fn->getNumberOfRequiredParameters());
        self::assertSame(['discount_percent', 'subtotal', 'insurance_coverage', 'tax_rate'], array_map(
            static fn (\ReflectionParameter $p): string => $p->getName(),
            $fn->getParameters(),
        ));
    }
}
