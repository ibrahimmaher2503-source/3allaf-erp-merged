<?php

declare(strict_types=1);

namespace Tests\Feature\QA;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\Supplier;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Platform\Models\Store;
use App\Modules\Purchasing\Actions\SaveAndPostPurchaseInvoiceAction;
use App\Modules\Retail\Actions\OpenShiftAction;
use App\Modules\Retail\Actions\RetailSaleAction;
use App\Modules\Retail\Models\Sale;
use App\Modules\Retail\Models\SalePayment;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

final class CombinedWarehouseCheckoutTest extends TestCase
{
    use DatabaseTransactions;

    public function test_purchase_into_configured_warehouse_and_pos_sale_debits_that_warehouse_once_on_retry(): void
    {
        require_once base_path('scripts/qa/fixture.php');
        $fixture = qaFixture();
        $actor = $fixture['admin'];
        $warehouse = $fixture['receiving'];
        $outlet = $fixture['store'];

        Store::query()->where('is_default_warehouse', true)->update(['is_default_warehouse' => null]);
        $warehouse->update(['is_default_warehouse' => true]);

        $product = Product::factory()->withBaseUnit()->for($fixture['category'])->create([
            'item_code' => 'QA-COMBINED-WH-PRODUCT',
            'sale_price' => '30.00',
            'average_cost' => '10.00',
        ]);
        $supplier = Supplier::factory()->create(['code' => 'QA-COMBINED-SUPPLIER']);

        $this->actingAs($actor)->withoutVite();
        $invoice = app(SaveAndPostPurchaseInvoiceAction::class)->execute(
            [
                'supplier_id' => $supplier->id,
                'store_id' => $warehouse->id,
                'supplier_reference' => 'QA-COMBINED-WH-4',
                'invoice_date' => now()->toDateString(),
                'currency_code' => 'EGP',
            ],
            [[
                'product_id' => $product->id,
                'quantity' => '4',
                'unit_cost' => '10',
                'base_consumer_price' => '30',
                'discount_type' => null,
                'discount_value' => '0',
                'tax_rate' => '0',
            ]],
            formToken: 'qa-combined-purchase-0001',
        );

        self::assertSame('approved', $invoice->status);
        self::assertSame('4.000000', $this->stockOnHand($product, $warehouse));
        self::assertSame('0.000000', $this->stockOnHand($product, $outlet));

        $shift = app(OpenShiftAction::class)->execute($actor, $fixture['drawer'], '0', 'qa-combined-shift-0001');
        $saleKey = 'qa-combined-sale-0001';
        $tenders = [['method' => $fixture['method'], 'amount' => '30.00', 'tendered' => '30.00']];
        $lines = [['product_id' => $product->id, 'quantity' => '1']];
        $sale = app(RetailSaleAction::class)->create($actor, $outlet, $lines, $saleKey, false, $tenders, ['tax_applicable' => false]);

        self::assertSame('approved', $sale->status);
        self::assertSame($outlet->id, $sale->store_id);
        self::assertSame($shift->id, $sale->shift_id);
        self::assertSame($fixture['drawer']->id, $sale->cash_drawer_id);
        self::assertSame('30.00', $sale->total);
        self::assertSame(1, SalePayment::query()->where('sale_id', $sale->id)->count());
        self::assertSame(1, StockMovement::query()->where('source_type', Sale::class)->where('source_id', $sale->id)->count());
        self::assertSame('3.000000', $this->stockOnHand($product, $warehouse));
        self::assertSame('0.000000', $this->stockOnHand($product, $outlet));

        $retry = app(RetailSaleAction::class)->create($actor, $outlet, $lines, $saleKey, false, $tenders, ['tax_applicable' => false]);

        self::assertSame($sale->id, $retry->id);
        self::assertSame(1, Sale::query()->where('idempotency_key', $saleKey)->count());
        self::assertSame(1, SalePayment::query()->where('sale_id', $sale->id)->count());
        self::assertSame(1, StockMovement::query()->where('source_type', Sale::class)->where('source_id', $sale->id)->count());
        self::assertSame('3.000000', $this->stockOnHand($product, $warehouse));
        self::assertSame('0.000000', $this->stockOnHand($product, $outlet));
    }

    private function stockOnHand(Product $product, Store $store): string
    {
        return (string) (StockBalance::query()
            ->where('product_id', $product->id)
            ->where('store_id', $store->id)
            ->value('on_hand') ?? '0.000000');
    }
}
