<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Catalog\Models\Supplier;
use App\Modules\Customer\Actions\CollectPosChangeAsDebtPaymentAction;
use App\Modules\Customer\Models\Customer;
use App\Modules\Customer\Models\CustomerReceipt;
use App\Modules\Customer\Support\CustomerBalance;
use App\Modules\Platform\Models\Company;
use App\Modules\Platform\Models\PaymentMethod;
use App\Modules\Purchasing\Actions\RecordSupplierPaymentWithExcessAction;
use App\Modules\Purchasing\Support\SupplierBalance;
use App\Modules\Retail\Models\CashMovement;
use App\Modules\Retail\Models\PosShift;
use App\Modules\Retail\Models\Sale;
use App\Modules\Retail\Services\ShiftExpectedTotalsService;
use App\Support\OldestOutstandingAllocator;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\TestCase;

/**
 * End-to-end checks of the owner-approved overpayment rules against the local feed-store database
 * (an open shift, a cash method, an active customer and supplier invoices). Everything runs inside
 * a transaction that is rolled back; the test skips when that local data is missing.
 */
final class OverpaymentDebtSettlementLocalTest extends TestCase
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

    private function openShift(): PosShift
    {
        $shift = PosShift::query()->where('cashier_id', $this->actor->id)->get()->first(fn (PosShift $shift): bool => $shift->getAttribute('status')->acceptsActivity());
        if ($shift === null) {
            self::markTestSkipped('No open local shift for the administrator.');
        }

        return $shift;
    }

    private function sale(PosShift $shift, Customer $customer, string $payable, string $applied, string $tendered, string $change, \DateTimeInterface $approvedAt): Sale
    {
        $cash = PaymentMethod::query()->where('type', 'cash')->where('status', 'active')->firstOrFail();
        $sale = Sale::query()->create([
            'branch_id' => $shift->branch_id, 'store_id' => $shift->store_id, 'cash_drawer_id' => $shift->cash_drawer_id, 'shift_id' => $shift->id,
            'cashier_id' => $this->actor->id, 'customer_id' => $customer->id, 'document_number' => 'TST-'.Str::upper(Str::random(8)), 'status' => 'approved',
            'idempotency_key' => 'TST-'.Str::uuid(), 'subtotal' => $payable, 'discount_total' => '0', 'tax_total' => '0', 'total' => $payable,
            'paid_total' => $applied, 'outstanding_amount' => bcsub($payable, $applied, 2), 'payment_status' => bccomp($applied, $payable, 2) >= 0 ? 'paid' : 'partial',
            'change_total' => $change, 'cash_rounding_amount' => '0', 'payable_total' => $payable, 'currency_code' => 'EGP', 'approved_at' => $approvedAt,
        ]);
        if (bccomp($applied, '0', 2) > 0) {
            DB::table('sale_payments')->insert([
                'sale_id' => $sale->id, 'payment_method_id' => $cash->id, 'method_code' => $cash->code, 'method_type' => 'cash', 'amount' => $applied,
                'tendered_amount' => $tendered, 'change_amount' => $change, 'idempotency_key' => 'TST-PAY-'.Str::uuid(), 'created_by' => $this->actor->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $sale;
    }

    public function test_change_kept_as_debt_payment_pays_oldest_invoice_first_and_keeps_shift_cash_balanced(): void
    {
        $shift = $this->openShift();
        $customer = Customer::query()->where('status', 'active')->firstOrFail();
        $balance = app(CustomerBalance::class);
        $old = $this->sale($shift, $customer, '300.00', '0.00', '0', '0', now()->subDays(3));
        $debtBefore = $balance->for($customer);
        self::assertGreaterThanOrEqual(0, bccomp($debtBefore, '300', 2));

        $company = Company::query()->findOrFail((int) DB::table('stores')->where('id', $shift->store_id)->value('company_id'));
        $openBefore = $balance->outstandingInvoices($customer, $this->actor, $company, 'EGP')
            ->map(fn (Sale $open): array => ['id' => (int) $open->id, 'outstanding' => (string) $open->current_outstanding]);
        $expectedBefore = app(ShiftExpectedTotalsService::class)->derive($shift->fresh());
        // customer pays 1,000 cash for a 600 sale: 400 change
        $sale = $this->sale($shift, $customer, '600.00', '600.00', '1000.00', '400.00', now());
        $receipt = app(CollectPosChangeAsDebtPaymentAction::class)->execute($this->actor, $sale);

        $kept = bccomp($debtBefore, '400', 2) < 0 ? bcadd($debtBefore, '0', 2) : '400.00';
        self::assertNotNull($receipt);
        self::assertSame(0, bccomp((string) $receipt->amount, $kept, 2));
        self::assertNull($receipt->cash_account_id, 'POS cash stays in the drawer, not a treasury account.');
        $expectedAllocations = app(OldestOutstandingAllocator::class)->allocate($openBefore, $kept);
        $actualAllocations = $receipt->allocations->mapWithKeys(fn ($row): array => [(int) $row->sale_id => bcadd((string) $row->amount, '0', 4)])->all();
        self::assertSame(array_map(fn ($v) => bcadd((string) $v, '0', 4), $expectedAllocations), $actualAllocations, 'Open invoices are paid oldest first.');
        self::assertArrayHasKey((int) array_key_first($expectedAllocations), $actualAllocations);
        self::assertSame(0, bccomp($balance->for($customer), bcsub($debtBefore, $kept, 4), 2), 'Customer debt drops by the kept amount.');

        $movement = CashMovement::query()->where('idempotency_key', 'POS-CHANGE-DEBT-CASH:'.$sale->id)->sole();
        self::assertSame((int) $shift->id, (int) $movement->shift_id);
        self::assertSame(0, bccomp((string) $movement->amount, $kept, 2));
        $expectedAfter = app(ShiftExpectedTotalsService::class)->derive($shift->fresh());
        // the drawer really gained 600 (sale) + kept change
        self::assertSame(0, bccomp(bcsub($expectedAfter['expected_cash'], $expectedBefore['expected_cash'], 2), bcadd('600', $kept, 2), 2));

        self::assertSame((int) $receipt->id, (int) app(CollectPosChangeAsDebtPaymentAction::class)->execute($this->actor, $sale)?->id, 'Replays return the same receipt.');
        self::assertSame(1, CustomerReceipt::query()->where('idempotency_key', 'POS-CHANGE-DEBT:'.$sale->id)->count());
        self::assertSame(0, bccomp(app(CollectPosChangeAsDebtPaymentAction::class)->keptFor($sale), $kept, 2));
    }

    public function test_change_is_not_kept_when_the_customer_owes_nothing(): void
    {
        $shift = $this->openShift();
        $customer = Customer::query()->create([
            'idempotency_key' => (string) Str::uuid(), 'name_ar' => 'عميل بلا مديونية', 'name_en' => 'No debt customer', 'status' => 'active',
            'phone_normalized' => '2010'.random_int(10000000, 99999999), 'created_by' => $this->actor->id,
            'created_branch_id' => $shift->branch_id, 'created_store_id' => $shift->store_id,
        ]);
        $sale = $this->sale($shift, $customer, '100.00', '100.00', '200.00', '100.00', now());

        self::assertNull(app(CollectPosChangeAsDebtPaymentAction::class)->execute($this->actor, $sale));
        self::assertSame(0, CashMovement::query()->where('idempotency_key', 'POS-CHANGE-DEBT-CASH:'.$sale->id)->count());
    }

    public function test_supplier_overpayment_settles_oldest_invoices_then_old_debt_or_advance_with_full_cash_out(): void
    {
        $supplier = Supplier::query()->where('status', 'active')->whereHas('purchaseInvoices', fn ($q) => $q->where('status', 'approved'))->first();
        $cash = PaymentMethod::query()->where('type', 'cash')->where('status', 'active')->first();
        if ($supplier === null || $cash === null) {
            self::markTestSkipped('No local supplier with approved invoices.');
        }
        $invoice = $supplier->purchaseInvoices()->where('status', 'approved')->orderBy('id')->firstOrFail();
        $company = Company::query()->findOrFail((int) DB::table('stores')->where('id', $invoice->store_id)->value('company_id'));
        $cashAccountId = (int) DB::table('cash_accounts')->where('company_id', $company->id)->where('type', 'cash')->where('status', 'active')->value('id');
        if ($cashAccountId === 0) {
            self::markTestSkipped('No local cash account.');
        }
        $balance = app(SupplierBalance::class);
        $owedBefore = $balance->for($supplier);
        $openTotal = $balance->outstandingInvoices($supplier, $this->actor, $company, 'EGP')->reduce(fn (string $sum, $row): string => bcadd($sum, (string) $row->current_outstanding, 4), '0.0000');
        $amount = bcadd($openTotal, '250', 2); // pays every open invoice and 250 more
        $cashBefore = (string) DB::table('cash_transactions')->where('cash_account_id', $cashAccountId)->sum('amount');

        $result = app(RecordSupplierPaymentWithExcessAction::class)->execute($this->actor, $supplier, $company, $cash, $amount, [(int) $invoice->id => '1'], (string) Str::uuid(), now()->toDateString(), 'EGP', $cashAccountId, 'TST-REF');

        self::assertSame(0, bccomp($result['leftover'], '250', 2));
        $allocated = array_reduce($result['allocations'], fn (string $sum, array $row): string => bcadd($sum, $row['amount'], 4), '0.0000');
        self::assertSame(0, bccomp($allocated, $openTotal, 2), 'Every open invoice is settled before anything goes to old debt.');
        self::assertSame('credit', $result['adjustment']->direction);
        self::assertSame(0, bccomp($balance->for($supplier), bcsub($owedBefore, $amount, 4), 2), 'Supplier balance drops by the whole payment.');
        $cashAfter = (string) DB::table('cash_transactions')->where('cash_account_id', $cashAccountId)->sum('amount');
        self::assertSame(0, bccomp(bcsub($cashBefore, $cashAfter, 4), $amount, 2), 'Cash leaves the account for the full amount.');
    }
}
