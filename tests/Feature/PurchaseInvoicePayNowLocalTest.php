<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Purchasing\Models\PurchaseInvoice;
use App\Modules\Purchasing\Models\SupplierPayment;
use App\Modules\Purchasing\Support\SupplierBalance;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\TestCase;

/**
 * Owner-approved "paid now" on purchase invoice approval, run through the real Livewire screen
 * against the local feed-store database inside a rolled-back transaction. Skips without that data.
 */
final class PurchaseInvoicePayNowLocalTest extends TestCase
{
    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        DB::beginTransaction();
        $actor = User::query()->where('status', 'active')->where('is_super_admin', true)->orderBy('id')->first();
        if ($actor === null) {
            self::markTestSkipped('Local super administrator not found.');
        }
        $this->actor = $actor;
        Auth::setUser($actor);
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        restore_exception_handler();
        restore_error_handler();
        parent::tearDown();
    }

    /** Creates and submits a 1,000 EGP invoice on the screen; returns the Livewire test and the invoice. */
    private function submittedInvoice(): array
    {
        $template = DB::table('purchase_invoice_lines')->join('purchase_invoices', 'purchase_invoices.id', '=', 'purchase_invoice_lines.purchase_invoice_id')
            ->where('purchase_invoices.status', 'approved')->select('purchase_invoices.supplier_id', 'purchase_invoices.store_id', 'purchase_invoice_lines.product_id', 'purchase_invoice_lines.product_unit_id')->first();
        if ($template === null) {
            self::markTestSkipped('No local approved purchase invoice to copy supplier/product from.');
        }
        $screen = Livewire::actingAs($this->actor)->test('purchasing::invoices')
            ->set('invoiceForm', ['supplier_id' => (string) $template->supplier_id, 'store_id' => (string) $template->store_id, 'purchase_order_id' => '', 'supplier_reference' => 'PAYNOW-TEST', 'invoice_date' => now()->toDateString(), 'currency_code' => 'EGP', 'notes' => '', 'lock_version' => 0])
            ->set('lineItems', [['product_id' => (string) $template->product_id, 'product_unit_id' => (string) $template->product_unit_id, 'purchase_order_line_id' => '', 'quantity' => '1', 'unit_cost' => '1000', 'base_consumer_price' => '0', 'discount_type' => '', 'discount_value' => '0', 'bonus_quantity' => '0', 'price_source' => 'none', 'price_date' => '', 'price_currency' => '']])
            ->call('saveInvoice');
        $invoice = PurchaseInvoice::query()->where('supplier_reference', 'PAYNOW-TEST')->latest('id')->firstOrFail();
        $screen->call('submitInvoice', $invoice->id)->call('openReceivingReview', $invoice->id);

        return [$screen, $invoice->fresh(), (int) DB::table('cash_accounts')->where('type', 'cash')->where('status', 'active')->value('id')];
    }

    public function test_approval_with_paid_now_records_the_supplier_payment_in_the_same_step(): void
    {
        [$screen, $invoice, $cashAccountId] = $this->submittedInvoice();
        self::assertStringContainsString('data-pay-now', $screen->html());
        $cashMethodId = (int) DB::table('payment_methods')->where('type', 'cash')->where('status', 'active')->value('id');

        $screen->set('payNowAmount', '400')->set('payNowMethodId', (string) $cashMethodId)->set('payNowCashAccountId', (string) $cashAccountId)->call('approveInvoice', $invoice->id)->assertHasNoErrors();

        $invoice->refresh();
        self::assertSame('approved', $invoice->status);
        $payment = SupplierPayment::query()->where('idempotency_key', 'PURCHASE-INVOICE-PAY-NOW:'.$invoice->id)->sole();
        self::assertSame(0, bccomp((string) $payment->amount, '400', 2));
        self::assertSame(0, bccomp((string) $payment->allocations()->where('purchase_invoice_id', $invoice->id)->sum('amount'), '400', 2), 'The payment is allocated to this invoice.');
        self::assertSame(0, bccomp(app(SupplierBalance::class)->outstandingForInvoice($invoice), bcsub((string) $invoice->total_amount, '400', 4), 2), 'The rest stays as debt on the invoice.');
    }

    public function test_approval_without_paid_now_is_unchanged(): void
    {
        [$screen, $invoice] = $this->submittedInvoice();
        $screen->call('approveInvoice', $invoice->id)->assertHasNoErrors();

        self::assertSame('approved', $invoice->fresh()->status);
        self::assertSame(0, SupplierPayment::query()->where('idempotency_key', 'PURCHASE-INVOICE-PAY-NOW:'.$invoice->id)->count());
    }

    public function test_a_failing_payment_rolls_the_approval_back(): void
    {
        [$screen, $invoice] = $this->submittedInvoice();
        $cashMethodId = (int) DB::table('payment_methods')->where('type', 'cash')->where('status', 'active')->value('id');

        // cash without a cash account must fail, and the invoice must stay unapproved
        $screen->set('payNowAmount', '300')->set('payNowMethodId', (string) $cashMethodId)->set('payNowCashAccountId', '')->call('approveInvoice', $invoice->id)->assertHasErrors('approval');

        self::assertNotSame('approved', $invoice->fresh()->status);
        self::assertSame(0, SupplierPayment::query()->where('idempotency_key', 'PURCHASE-INVOICE-PAY-NOW:'.$invoice->id)->count());
    }
}
