<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\Supplier;
use App\Modules\Platform\Models\Store;
use App\Modules\Purchasing\Actions\SaveAndPostPurchaseInvoiceAction;
use App\Modules\Purchasing\Actions\SavePurchaseInvoiceAction;
use App\Support\QaDemoSafety;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class DemoPurchasingSeeder extends Seeder
{
    public function run(): void
    {
        QaDemoSafety::assertAllowed();
        DB::transaction(function (): void {
            $administrator = User::query()->where('username', 'qa-admin')->firstOrFail();
            $supplier = Supplier::query()->where('code', 'QA-SUPPLIER')->firstOrFail();
            $warehouse = Store::query()->where('code', 'QA-SAHIL-WH')->firstOrFail();
            $product = Product::query()->where('item_code', 'QA-PURCHASE')->firstOrFail();
            Auth::login($administrator);
            try {
                // Keep a legacy draft sample alongside an invoice posted through the current workflow.
                $draft = app(SavePurchaseInvoiceAction::class)->execute([
                    'supplier_id' => $supplier->id,
                    'store_id' => $warehouse->id,
                    'supplier_reference' => 'QA-DRAFT-INVOICE',
                    'invoice_date' => now()->toDateString(),
                    'currency_code' => 'EGP',
                    'notes' => fake()->sentence(),
                ], [[
                    'product_id' => $product->id,
                    'quantity' => '2.000000',
                    'unit_cost' => '45.0000',
                    'discount_type' => null,
                    'discount_value' => '0.0000',
                    'tax_rate' => '0.0000',
                ]]);
                if ($draft->status !== 'draft') {
                    throw new \LogicException('QA purchase invoice draft unexpectedly posted stock.');
                }

                app(SaveAndPostPurchaseInvoiceAction::class)->execute([
                    'supplier_id' => $supplier->id,
                    'store_id' => $warehouse->id,
                    'supplier_reference' => 'QA-APPROVED-INVOICE',
                    'invoice_date' => now()->toDateString(),
                    'currency_code' => 'EGP',
                    'notes' => fake()->sentence(),
                ], [[
                    'product_id' => $product->id,
                    'quantity' => '10.000000',
                    'unit_cost' => '45.0000',
                    'discount_type' => null,
                    'discount_value' => '0.0000',
                    'tax_rate' => '0.0000',
                ]]);
            } finally {
                Auth::logout();
            }
        });
    }
}
