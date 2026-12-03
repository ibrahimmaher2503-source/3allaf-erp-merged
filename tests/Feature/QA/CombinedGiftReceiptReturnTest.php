<?php

declare(strict_types=1);

namespace Tests\Feature\QA;

use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Customer\Models\Customer;
use App\Modules\Customer\Models\CustomerReceipt;
use App\Modules\Customer\Models\CustomerReceiptAllocation;
use App\Modules\Customer\Support\CustomerBalance;
use App\Modules\Inventory\Actions\PostInventoryMovement;
use App\Modules\Inventory\Models\InventoryBatch;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Platform\Models\Branch;
use App\Modules\Platform\Models\Company;
use App\Modules\Platform\Models\PaymentMethod;
use App\Modules\Platform\Models\Permission;
use App\Modules\Platform\Models\Role;
use App\Modules\Platform\Models\Store;
use App\Modules\Platform\Support\RequestPermissionLookup;
use App\Modules\Retail\Actions\GiftReceiptAction;
use App\Modules\Retail\Actions\RetailReturnAction;
use App\Modules\Retail\Models\GiftCard;
use App\Modules\Retail\Models\RetailReturn;
use App\Modules\Retail\Models\Sale;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class CombinedGiftReceiptReturnTest extends TestCase
{
    use DatabaseTransactions;

    private User $actor;

    private User $reviewer;

    private Store $outlet;

    private Store $warehouse;

    private Product $product;

    private Customer $customer;

    private PaymentMethod $cash;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actor = User::factory()->create(['status' => 'active']);
        $this->reviewer = User::factory()->create(['status' => 'active']);
        $company = Company::factory()->create();
        $branch = Branch::factory()->for($company)->create();
        $this->actor->branchScopes()->create(['branch_id' => $branch->id, 'status' => 'active']);
        $this->reviewer->branchScopes()->create(['branch_id' => $branch->id, 'status' => 'active']);

        // The production contract has one default warehouse, so isolate this fixture's source explicitly.
        Store::query()->where('is_default_warehouse', true)->update(['is_default_warehouse' => null]);
        $this->outlet = Store::factory()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'type' => 'selling',
            'name_en' => 'Combined QA Outlet',
        ]);
        $this->warehouse = Store::factory()->warehouse()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'is_default_warehouse' => true,
            'name_en' => 'Combined QA Default Warehouse',
        ]);
        DB::table('user_store_scopes')->insert([
            ['user_id' => $this->actor->id, 'store_id' => $this->outlet->id, 'status' => 'active'],
            ['user_id' => $this->actor->id, 'store_id' => $this->warehouse->id, 'status' => 'active'],
            ['user_id' => $this->reviewer->id, 'store_id' => $this->outlet->id, 'status' => 'active'],
            ['user_id' => $this->reviewer->id, 'store_id' => $this->warehouse->id, 'status' => 'active'],
        ]);
        $this->grantPermissions($this->actor, [
            'gift_cards.issue',
            'gift_receipts.issue',
            'pos_sales.print',
            'returns.approve',
            'returns.complete',
            'returns.create',
            'returns.print',
            'returns.submit',
            'returns.view',
        ]);
        $this->grantPermissions($this->reviewer, [
            'gift_cards.issue',
            'pos_sales.print',
            'returns.approve',
            'returns.complete',
            'returns.print',
            'returns.view',
        ]);

        $this->customer = Customer::factory()->credit()->create([
            'name_en' => 'Combined QA Customer',
            'created_by' => $this->actor->id,
            'created_branch_id' => $branch->id,
            'created_store_id' => $this->outlet->id,
        ]);
        $this->product = Product::factory()->create([
            'name_en' => 'Combined QA Product',
            'sale_price' => '100.00',
            'average_cost' => '10.00',
        ]);
        $this->cash = PaymentMethod::factory()->create([
            'code' => 'combined-qa-cash-'.Str::lower(Str::random(8)),
            'name_en' => 'Combined QA Cash',
            'type' => 'cash',
            'status' => 'active',
        ]);

        $this->actingAs($this->actor)->withoutVite();
    }

    public function test_legacy_return_without_sale_movement_uses_batch_available_at_return_store(): void
    {
        $product = Product::factory()->withBatchTracking()->create([
            'name_en' => 'Combined QA Batch Product',
            'sale_price' => '100.00',
            'average_cost' => '10.00',
        ]);
        $earlierBatch = InventoryBatch::query()->create([
            'product_id' => $product->id,
            'batch_number' => 'COMBINED-EARLIER',
            'expiry_date' => now()->addDays(30)->toDateString(),
            'status' => 'active',
        ]);
        $returnStoreBatch = InventoryBatch::query()->create([
            'product_id' => $product->id,
            'batch_number' => 'COMBINED-RETURN-STORE',
            'expiry_date' => now()->addDays(60)->toDateString(),
            'status' => 'active',
        ]);
        app(PostInventoryMovement::class)->execute($product->id, $this->outlet->id, '1', 'opening_inventory', '10.0000', 'combined-batch-outlet-opening', batchId: $earlierBatch->id);
        app(PostInventoryMovement::class)->execute($product->id, $this->warehouse->id, '1', 'opening_inventory', '10.0000', 'combined-batch-warehouse-opening', batchId: $returnStoreBatch->id);

        $sale = Sale::query()->create([
            'branch_id' => $this->outlet->branch_id,
            'cashier_id' => $this->actor->id,
            'customer_id' => $this->customer->id,
            'document_number' => 'COMBINED-QA-BATCH-SALE-0001',
            'status' => 'approved',
            'store_id' => $this->warehouse->id,
            'idempotency_key' => 'combined-qa-batch-sale-0001',
            'subtotal' => '100.00',
            'discount_total' => '0.00',
            'tax_total' => '0.00',
            'tax_applicable' => false,
            'total' => '100.00',
            'paid_total' => '100.00',
            'outstanding_amount' => '0.0000',
            'payment_status' => 'paid',
            'change_total' => '0.00',
            'cash_rounding_amount' => '0.00',
            'payable_total' => '100.00',
            'currency_code' => 'EGP',
            'approved_at' => now(),
            'lock_version' => 1,
        ]);
        $line = $sale->lines()->create([
            'product_id' => $product->id,
            'line_number' => 1,
            'item_code' => $product->item_code,
            'name_ar' => $product->name_ar,
            'name_en' => $product->name_en,
            'quantity' => '1',
            'unit_price' => '100.0000',
            'gross_amount' => '100.00',
            'discount_amount' => '0.00',
            'net_amount' => '100.00',
        ]);
        $sale->payments()->create([
            'payment_method_id' => $this->cash->id,
            'method_code' => $this->cash->code,
            'method_type' => 'cash',
            'amount' => '100.00',
            'tendered_amount' => '100.00',
            'change_amount' => '0.00',
            'idempotency_key' => 'combined-qa-batch-sale-payment-0001',
            'created_by' => $this->actor->id,
        ]);

        $action = app(RetailReturnAction::class);
        $draft = $action->create($this->actor, [
            'source_sale_id' => $sale->id,
            'settlement_type' => 'gift_card',
            'reason' => 'Combined QA legacy batch return',
            'lines' => [[
                'sale_line_id' => $line->id,
                'quantity' => '1',
                'condition' => 'sellable',
                'disposition' => 'restock',
                'return_store_id' => $this->warehouse->id,
            ]],
        ], 'combined-batch-return-create-0001');
        $approved = $action->approve($this->reviewer, $action->submit($this->actor, $draft));
        $completed = $action->complete($this->reviewer, $approved, 'combined-batch-return-complete-0001');
        $returnMovement = StockMovement::query()->where('source_type', RetailReturn::class)->where('source_id', $completed->id)->sole();

        self::assertSame($returnStoreBatch->id, $returnMovement->batch_id);
    }

    public function test_linked_gift_card_return_restock_and_receipt_breakdown_are_single_postings(): void
    {
        [$sale, $line, $saleMovement] = $this->saleWithLaterReceipt();
        $giftReceipt = app(GiftReceiptAction::class)->issue(
            $this->actor,
            $sale,
            'combined-gift-receipt-issue-0001',
            [$line->id],
        );

        $action = app(RetailReturnAction::class);
        $draft = $action->create($this->actor, [
            'source_gift_receipt_id' => $giftReceipt->id,
            'settlement_type' => 'gift_card',
            'reason' => 'Combined QA linked Gift Card return',
            'lines' => [[
                'sale_line_id' => $line->id,
                'quantity' => '1',
                'condition' => 'sellable',
                'disposition' => 'restock',
                'return_store_id' => $this->warehouse->id,
            ]],
        ], 'combined-gift-return-create-0001');
        $approved = $action->approve($this->reviewer, $action->submit($this->actor, $draft));
        $completed = $action->complete($this->reviewer, $approved, 'combined-gift-return-complete-0001');
        $replayed = $action->complete($this->reviewer, $completed, 'combined-gift-return-complete-0001');

        self::assertSame($completed->id, $replayed->id);
        self::assertSame($sale->id, $completed->source_sale_id);
        self::assertSame($giftReceipt->id, $completed->source_gift_receipt_id);
        self::assertSame('completed', $completed->status);
        self::assertSame('40.00', (string) $completed->ar_reduction_value);
        self::assertSame('0.00', (string) $completed->actual_refund_value);
        self::assertSame('60.00', (string) $completed->settlement_value);
        self::assertSame('60.00', (string) $completed->financial_reversal_snapshot['gift_card_amount']);

        $returnMovement = StockMovement::query()
            ->where('source_type', RetailReturn::class)
            ->where('source_id', $completed->id)
            ->sole();
        self::assertSame((int) $saleMovement->store_id, (int) $returnMovement->store_id);
        self::assertSame((int) $saleMovement->id, (int) $returnMovement->reversal_of_id);
        self::assertSame((int) $this->warehouse->id, (int) $completed->lines->sole()->return_store_id);
        self::assertSame('1.000000', (string) StockBalance::query()->where('product_id', $this->product->id)->where('store_id', $this->warehouse->id)->value('on_hand'));
        self::assertSame(0, StockMovement::query()->where('source_type', RetailReturn::class)->where('source_id', $completed->id)->where('store_id', $this->outlet->id)->count());

        $giftCard = GiftCard::query()->where('source_type', RetailReturn::class)->where('source_id', (string) $completed->id)->sole();
        self::assertSame('60.00', (string) $giftCard->issued_value);
        self::assertSame('60.00', (string) $giftCard->balance);
        self::assertSame(1, $giftCard->ledger()->where('event_type', 'issue')->count());
        self::assertSame(1, $completed->settlements()->where('gift_card_id', $giftCard->id)->where('amount', '60.00')->count());
        self::assertSame('used', $giftReceipt->fresh()->status);
        self::assertSame($completed->id, $giftReceipt->fresh()->used_return_id);

        $settlement = app(CustomerBalance::class)->settlementForSale($sale->fresh());
        self::assertSame('20.0000', $settlement['receipt_allocations']);
        self::assertSame('40.0000', $settlement['return_credits']);
        self::assertSame('0.0000', $settlement['outstanding']);
        self::assertSame('0.0000', app(CustomerBalance::class)->for($this->customer->fresh()));

        $saleReceipt = $this->actingAs($this->actor)->get(route('sales.receipt.thermal', $sale->fresh()));
        $saleReceipt->assertOk()
            ->assertSee(__('Later receipts applied to this invoice'))
            ->assertSee(__('Returns credited to this invoice'))
            ->assertSee(__('This invoice on account'))
            ->assertSee(__('Customer total debt'));
        self::assertSame(1, substr_count($saleReceipt->getContent(), __('Returns credited to this invoice')));
        self::assertStringContainsString('20.00', $saleReceipt->getContent());
        self::assertStringContainsString('40.00', $saleReceipt->getContent());

        $returnReceipt = $this->get(route('returns.print', $completed));
        $returnReceipt->assertOk()
            ->assertSee(__('Refund / return receipt'))
            ->assertSee(__('Final refund'))
            ->assertSee('60.00')
            ->assertSee($giftCard->identifier);
    }

    /** @return array{0: Sale, 1: \App\Modules\Retail\Models\SaleLine, 2: StockMovement} */
    private function saleWithLaterReceipt(): array
    {
        $sale = Sale::query()->create([
            'branch_id' => $this->outlet->branch_id,
            'store_id' => $this->outlet->id,
            'cashier_id' => $this->actor->id,
            'customer_id' => $this->customer->id,
            'document_number' => 'COMBINED-QA-SALE-0001',
            'status' => 'draft',
            'idempotency_key' => 'combined-qa-sale-0001',
            'subtotal' => '100.00',
            'discount_total' => '0.00',
            'tax_total' => '0.00',
            'tax_applicable' => false,
            'total' => '100.00',
            'paid_total' => '40.00',
            'outstanding_amount' => '60.0000',
            'payment_status' => 'partial',
            'change_total' => '0.00',
            'cash_rounding_amount' => '0.00',
            'payable_total' => '100.00',
            'currency_code' => 'EGP',
            'approved_at' => null,
            'lock_version' => 1,
        ]);
        $line = $sale->lines()->create([
            'product_id' => $this->product->id,
            'line_number' => 1,
            'item_code' => $this->product->item_code,
            'name_ar' => $this->product->name_ar,
            'name_en' => $this->product->name_en,
            'quantity' => '1',
            'unit_price' => '100.0000',
            'gross_amount' => '100.00',
            'discount_amount' => '0.00',
            'net_amount' => '100.00',
        ]);
        $sale->payments()->create([
            'payment_method_id' => $this->cash->id,
            'method_code' => $this->cash->code,
            'method_type' => 'cash',
            'amount' => '40.00',
            'tendered_amount' => '40.00',
            'change_amount' => '0.00',
            'idempotency_key' => 'combined-qa-sale-payment-0001',
            'created_by' => $this->actor->id,
        ]);

        app(PostInventoryMovement::class)->execute(
            (int) $this->product->id,
            (int) $this->warehouse->id,
            '1',
            'opening_inventory',
            '10.0000',
            'combined-qa-opening-0001',
            requireFirstMovement: true,
        );
        $saleMovement = app(PostInventoryMovement::class)->execute(
            (int) $this->product->id,
            (int) $this->warehouse->id,
            '-1',
            'sale',
            null,
            'combined-qa-sale-movement-0001',
            Sale::class,
            (int) $sale->id,
            (int) $line->id,
        );
        $line->update(['stock_movement_id' => $saleMovement->id, 'consumed_cost' => $saleMovement->consumed_cost]);
        $sale->update(['status' => 'approved', 'approved_at' => now()]);

        $receipt = CustomerReceipt::query()->create([
            'customer_id' => $this->customer->id,
            'store_id' => $this->outlet->id,
            'payment_method_id' => $this->cash->id,
            'receipt_date' => now()->toDateString(),
            'currency_code' => 'EGP',
            'amount' => '20.0000',
            'reference' => 'COMBINED-QA-RECEIPT-0001',
            'status' => 'approved',
            'created_by' => $this->actor->id,
            'approved_by' => $this->actor->id,
            'approved_at' => now(),
            'idempotency_key' => 'combined-qa-customer-receipt-0001',
            'payload_hash' => hash('sha256', 'combined-qa-customer-receipt-0001'),
        ]);
        CustomerReceiptAllocation::query()->create([
            'customer_receipt_id' => $receipt->id,
            'sale_id' => $sale->id,
            'amount' => '20.0000',
        ]);

        return [$sale->fresh(['lines', 'payments']), $line->fresh(['stockMovement']), $saleMovement];
    }

    /** @param list<string> $codes */
    private function grantPermissions(User $user, array $codes): void
    {
        $role = Role::query()->create([
            'code' => 'COMBINED-QA-'.strtoupper(Str::random(10)),
            'name_ar' => 'صلاحيات اختبار الإيصال والمرتجع',
            'name_en' => 'Combined receipt return QA role',
            'status' => 'active',
        ]);
        $permissionIds = [];
        foreach (array_values(array_unique($codes)) as $code) {
            [$module, $action] = explode('.', $code, 2);
            $permissionIds[] = Permission::query()->firstOrCreate(
                ['code' => $code],
                ['module' => $module, 'action' => $action, 'status' => 'active'],
            )->id;
        }
        $role->permissions()->syncWithoutDetaching($permissionIds);
        $user->roles()->syncWithoutDetaching([$role->id]);
        $user->unsetRelation('roles');
        app()->forgetInstance(RequestPermissionLookup::class);
        request()->attributes->remove('permission_lookup.'.$user->id);
    }
}
