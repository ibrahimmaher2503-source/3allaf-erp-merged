<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Purchasing\Actions\RecordSupplierPaymentWithExcessAction;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;

/** Supplier overpayment: selected invoices first, then oldest open invoices, then a leftover for old debt / advance. */
final class SupplierPaymentExcessSplitTest extends TestCase
{
    private ?Container $previous = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previous = Container::getInstance();
        Container::setInstance(new Application(dirname(__DIR__, 2)));
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previous);
        parent::tearDown();
    }

    private function split(array $open, string $amount, array $requested): array
    {
        return (new RecordSupplierPaymentWithExcessAction)->split($open, $amount, $requested);
    }

    private function allocations(array $result): array
    {
        return collect($result['allocations'])->mapWithKeys(fn (array $row): array => [$row['purchase_invoice_id'] => $row['amount']])->all();
    }

    public function test_exact_payment_keeps_the_selected_allocation_and_has_no_leftover(): void
    {
        $result = $this->split([10 => '300', 11 => '500'], '500', [11 => '500']);

        self::assertSame([11 => '500.0000'], $this->allocations($result));
        self::assertSame('0.0000', $result['leftover']);
    }

    public function test_excess_over_the_selected_invoice_pays_the_oldest_other_invoices(): void
    {
        // invoice 10 is the oldest, 12 the newest; the user picked 12 and paid 900
        $result = $this->split([10 => '300', 11 => '250', 12 => '400'], '900', [12 => '400']);

        self::assertSame([12 => '400.0000', 10 => '300.0000', 11 => '200.0000'], $this->allocations($result));
        self::assertSame('0.0000', $result['leftover']);
    }

    public function test_amount_above_every_open_invoice_leaves_a_leftover_for_old_debt_or_advance(): void
    {
        $result = $this->split([10 => '300', 11 => '200'], '800', [11 => '200']);

        self::assertSame([11 => '200.0000', 10 => '300.0000'], $this->allocations($result));
        self::assertSame('300.0000', $result['leftover']);
    }

    public function test_typed_amount_above_an_invoice_outstanding_is_capped_and_the_rest_flows_on(): void
    {
        // single-invoice path: the user typed the whole payment against invoice 11 (outstanding 200)
        $result = $this->split([10 => '150', 11 => '200'], '500', [11 => '500']);

        self::assertSame([11 => '200.0000', 10 => '150.0000'], $this->allocations($result));
        self::assertSame('150.0000', $result['leftover']);
    }

    public function test_no_open_invoices_sends_everything_to_the_leftover(): void
    {
        $result = $this->split([], '250.50', []);

        self::assertSame([], $result['allocations']);
        self::assertSame('250.5000', $result['leftover']);
    }
}
