<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductSupplier;
use App\Modules\Catalog\Models\Supplier;
use App\Modules\Inventory\Models\BagOpeningRule;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Platform\Models\Store;
use App\Modules\Platform\Support\AuthorizedCompanyContext;
use App\Modules\Pricing\Services\EffectivePriceResolver;
use App\Modules\Purchasing\Models\PurchaseInvoice;
use App\Modules\Purchasing\Models\PurchaseInvoiceLine;
use App\Modules\Purchasing\Queries\SupplierProductPrice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class TransactionProductSearchController extends Controller
{
    private const ABILITIES = [
        'purchase_orders.create', 'purchase_orders.edit',
        'purchase_invoices.draft', 'purchase_invoices_supplier_returns.create', 'purchase_invoices_supplier_returns.edit',
        'purchase_returns.create', 'purchase_returns.edit',
        'transfers.create', 'transfers.edit', 'transfers.approve', 'inventory_stock_card.create', 'inventory_stock_card.edit', 'stock_counts.participate',
        'pos_sales.create', 'returns.create',
        'quotations.create', 'quotations.edit',
        'party_bookings_invoices.create', 'party_bookings_invoices.edit',
        'party_operating_orders_consumables.create', 'party_operating_orders_consumables.edit',
        'products_categories_brands.create', 'products_categories_brands.edit',
    ];

    public function __invoke(Request $request, SupplierProductPrice $prices): JsonResponse
    {
        /** @var User|null $actor */
        $actor = $request->user();
        $bagOpeningLookup = $request->query('context') === 'bag_opening';
        abort_unless($actor instanceof User && ($actor->is_super_admin
            || ($bagOpeningLookup && $actor->can('inventory_stock_card.open_bag'))
            || collect(self::ABILITIES)->contains(fn (string $ability): bool => $actor->can($ability))), 403);

        $term = trim((string) $request->query('q', ''));
        if ($term === '' || mb_strlen($term) > 190) {
            return response()->json(['data' => []]);
        }

        $bagRuleLookup = $request->query('context') === 'bag_rule';
        $bagStore = null;
        if ($bagOpeningLookup || $bagRuleLookup) {
            abort_unless($actor->can('inventory_stock_card.view') && $actor->can($bagOpeningLookup ? 'inventory_stock_card.open_bag' : 'products_categories_brands.edit'), 403);
            $bagStore = Store::query()->visibleTo($actor)->where('status', 'active')->whereNotNull('company_id')->findOrFail($request->integer('source_store_id'));
        }

        $supplierReturnLookup = $request->query('context') === 'purchase_return';
        $catalogLookup = $request->query('context') === 'catalog';
        if ($catalogLookup) {
            abort_unless($actor->can('products_categories_brands.create') || $actor->can('products_categories_brands.edit'), 403);
        }
        if ($supplierReturnLookup) {
            abort_unless($actor->can('purchase_returns.create') || $actor->can('purchase_returns.edit'), 403);
        }
        $purchasing = $request->query('context') === 'purchasing' || $supplierReturnLookup;
        $transferLookup = $request->query('context') === 'transfer';
        $supplierId = $bagStore === null ? $request->integer('supplier_id') : 0;
        $supplierOnly = $purchasing && $request->boolean('supplier_only', $supplierReturnLookup);
        $currencyCode = trim((string) $request->query('currency_code', '')) ?: null;
        $sourceInvoiceId = $bagStore === null ? $request->integer('purchase_invoice_id') : 0;
        $sourceStore = null;
        if ($transferLookup) {
            $sourceStore = Store::query()->visibleTo($actor)->where('status', 'active')->findOrFail($request->integer('source_store_id'));
        }

        if ($purchasing && ! $supplierReturnLookup && $supplierId < 1) {
            return response()->json(['data' => [], 'meta' => ['supplier_required' => true]]);
        }
        if ($supplierId > 0) {
            Supplier::query()->active()->findOrFail($supplierId);
        }

        $sourceInvoice = null;
        if ($sourceInvoiceId > 0) {
            abort_unless($actor->can('purchase_returns.create') || $actor->can('purchase_returns.edit'), 403);
            $sourceInvoice = PurchaseInvoice::query()
                ->whereIn('store_id', Store::query()->visibleTo($actor)->select('id'))
                ->where('status', 'approved')
                ->where('supplier_id', $supplierId)
                ->findOrFail($sourceInvoiceId);
        }

        $company = app(AuthorizedCompanyContext::class)->resolve(
            $actor,
            $bagStore?->company_id ?: $request->integer('company_id') ?: $sourceInvoice?->store?->company_id ?: $sourceStore?->company_id,
        );

        $escaped = addcslashes($term, '\\%_');
        $prefix = $escaped.'%';
        $contained = '%'.$escaped.'%';
        $normalizedTerm = $this->normalizeArabicTerm($term);
        $normalizedContained = '%'.addcslashes($normalizedTerm, '\\%_').'%';
        $normalizedSql = $this->normalizedNameArExpression();
        $normalizedTokens = $normalizedTerm === ''
            ? []
            : array_slice(array_values(array_filter(explode(' ', $normalizedTerm), static fn (string $token): bool => $token !== '')), 0, 6);
        $rawTokens = array_slice(array_values(array_filter(preg_split('/\s+/u', trim($term)) ?: [], static fn (string $token): bool => $token !== '')), 0, 6);

        $applySearch = function ($query) use ($term, $prefix, $contained, $supplierId, $normalizedTerm, $normalizedContained, $normalizedSql, $normalizedTokens, $rawTokens): void {
            $query->where('item_code', $term)->orWhere('model_number', $term)
                ->orWhere('item_code', 'like', $prefix)->orWhere('model_number', 'like', $prefix)
                ->orWhereHas('barcodes', fn ($barcodes) => $barcodes->active()->where(fn ($barcode) => $barcode->where('barcode', 'like', $prefix)->orWhere('barcode', 'like', $contained)))
                ->orWhere('name_ar', 'like', $contained)->orWhere('name_en', 'like', $contained)
                ->when($normalizedTerm !== '', fn ($q) => $q->orWhereRaw($normalizedSql.' LIKE ?', [$normalizedContained]))
                ->when(count($normalizedTokens) > 1, function ($q) use ($normalizedSql, $normalizedTokens): void {
                    $q->orWhere(function ($allTokens) use ($normalizedSql, $normalizedTokens): void {
                        foreach ($normalizedTokens as $token) {
                            $allTokens->whereRaw($normalizedSql.' LIKE ?', ['%'.addcslashes($token, '\\%_').'%']);
                        }
                    });
                })
                ->when(count($rawTokens) > 1, function ($q) use ($rawTokens): void {
                    $q->orWhere(function ($allTokens) use ($rawTokens): void {
                        foreach ($rawTokens as $token) {
                            $allTokens->where('name_en', 'like', '%'.addcslashes($token, '\\%_').'%');
                        }
                    });
                })
                ->orWhere('item_code', 'like', $contained)->orWhere('model_number', 'like', $contained)
                ->when($supplierId > 0, fn ($q) => $q->orWhereHas('productSuppliers', fn ($relations) => $relations->where('supplier_id', $supplierId)->where('supplier_item_code', 'like', $contained)));
        };

        $prepareQuery = function ($baseQuery) use ($supplierId, $supplierOnly, $sourceInvoice, $applySearch) {
            return $baseQuery
                ->with([
                    'barcodes' => fn ($query) => $query->active()->orderByDesc('is_primary'),
                    'productSuppliers' => fn ($query) => $query->where('supplier_id', $supplierId),
                ])
                ->when($supplierOnly, fn ($query) => $query->whereHas('productSuppliers', fn ($relations) => $relations->where('supplier_id', $supplierId)))
                ->when($sourceInvoice !== null, fn ($query) => $query->whereIn('products.id', PurchaseInvoiceLine::query()->where('purchase_invoice_id', $sourceInvoice->id)->select('product_id')))
                ->where($applySearch);
        };

        if ($bagStore === null) {
            $productsQuery = $prepareQuery(
                Product::query()->when(! $catalogLookup, fn ($query) => $query->sellable())->availableToCompany((int) $company->id)
            );
        } elseif ($bagOpeningLookup) {
            $configuredQuery = $prepareQuery(
                BagOpeningRule::eligibleProducts($bagStore, atStore: true)
                    ->whereIn('products.id', BagOpeningRule::query()->where('company_id', $company->id)->select('bag_product_id'))
            );
            if ((clone $configuredQuery)->exists()) {
                $productsQuery = $configuredQuery;
            } else {
                $eligibleBagUnitQuery = $prepareQuery(
                    BagOpeningRule::eligibleProducts($bagStore, atStore: true)
                        ->whereHas('baseProductUnit.unit', fn ($unit) => $unit->where('status', 'active')->whereIn('code', ['BAG', 'PIECE']))
                );
                $productsQuery = (clone $eligibleBagUnitQuery)->exists()
                    ? $eligibleBagUnitQuery
                    : $prepareQuery(BagOpeningRule::eligibleProducts($bagStore, atStore: true));
            }
        } else {
            $productsQuery = $prepareQuery(BagOpeningRule::eligibleProducts($bagStore, atStore: false));
        }

        $exactProductIds = (clone $productsQuery)
            ->where(function ($query) use ($term, $supplierId): void {
                $query->where('item_code', $term)
                    ->orWhere('model_number', $term)
                    ->orWhereHas('barcodes', fn ($barcodes) => $barcodes->active()->where('barcode', $term))
                    ->when($supplierId > 0, fn ($query) => $query->orWhereHas('productSuppliers', fn ($relations) => $relations->where('supplier_id', $supplierId)->where('supplier_item_code', $term)));
            })
            ->limit(2)
            ->pluck('products.id');
        $uniqueExactProductId = $exactProductIds->count() === 1 ? (int) $exactProductIds->first() : null;

        $products = $productsQuery
            ->when(
                $supplierId > 0 && ! $supplierOnly,
                fn ($query) => $query->orderByRaw(
                    'CASE WHEN item_code = ? OR model_number = ? OR EXISTS (SELECT 1 FROM barcodes WHERE barcodes.product_id = products.id AND barcodes.status = ? AND barcodes.barcode = ?) THEN 0 WHEN item_code LIKE ? OR model_number LIKE ? THEN 1 WHEN EXISTS (SELECT 1 FROM product_suppliers WHERE product_suppliers.product_id = products.id AND product_suppliers.supplier_id = ?) THEN 2 ELSE 3 END',
                    [$term, $term, 'active', $term, $prefix, $prefix, $supplierId],
                ),
                fn ($query) => $query->orderByRaw(
                    'CASE WHEN item_code = ? OR model_number = ? OR EXISTS (SELECT 1 FROM barcodes WHERE barcodes.product_id = products.id AND barcodes.status = ? AND barcodes.barcode = ?) THEN 0 WHEN item_code LIKE ? OR model_number LIKE ? THEN 1 ELSE 2 END',
                    [$term, $term, 'active', $term, $prefix, $prefix],
                ),
            )
            ->orderBy('item_code')
            ->limit(20)
            ->get();

        $mayViewCost = $actor->can('products_categories_brands.cost_view')
            || collect(['purchase_orders.create', 'purchase_orders.edit', 'purchase_invoices.draft', 'purchase_returns.create', 'purchase_returns.edit', 'inventory_stock_card.create', 'inventory_stock_card.edit', 'transfers.create', 'transfers.edit'])
                ->contains(fn (string $ability): bool => $actor->can($ability));

        $supplierProductsEmpty = $supplierOnly && ! ProductSupplier::query()->where('supplier_id', $supplierId)->exists();

        return response()->json(['data' => $products->map(function (Product $product) use ($term, $mayViewCost, $supplierId, $currencyCode, $prices, $uniqueExactProductId, $company, $sourceStore): array {
            $barcodes = $product->barcodes->pluck('barcode')->filter()->values();
            $supplierProduct = $product->productSuppliers->first();
            $identifiers = collect([$product->item_code, $product->model_number, $supplierProduct?->supplier_item_code])->merge($barcodes)->filter()->map(fn ($value) => mb_strtolower(trim((string) $value)))->unique()->values();
            $price = $supplierId > 0 && $mayViewCost
                ? $prices->resolve($product, $supplierId, (int) $company->id, $currencyCode)
                : ['unit_cost' => $mayViewCost ? $product->average_cost : null, 'price_source' => $mayViewCost ? 'fallback_cost' : 'none', 'price_date' => null, 'price_currency' => $currencyCode];
            $balance = $sourceStore ? StockBalance::query()->where('store_id', $sourceStore->id)->where('product_id', $product->id)->first() : null;
            $sellingPrice = $sourceStore ? app(EffectivePriceResolver::class)->resolve($product->id, $sourceStore->id)?->amount : null;

            return [
                'id' => $product->id,
                'item_code' => $product->item_code,
                'model_number' => $product->model_number,
                'name_ar' => $product->name_ar,
                'name_en' => $product->name_en,
                'barcodes' => $barcodes,
                'unit_of_measure' => $product->unit_of_measure,
                'supplier_item_code' => $supplierProduct?->supplier_item_code,
                'is_linked_supplier' => $supplierProduct !== null,
                'supplier_last_price' => $supplierProduct?->last_purchase_price !== null ? (string) $supplierProduct->last_purchase_price : null,
                'supplier_last_date' => $supplierProduct?->last_purchase_date?->toDateString(),
                'unit_cost' => $price['unit_cost'],
                'price_source' => $price['price_source'],
                'price_date' => $price['price_date'],
                'price_currency' => $price['price_currency'],
                'unit_price' => $product->sale_price,
                'available_quantity' => $sourceStore ? bcsub((string) ($balance?->on_hand ?? '0'), (string) ($balance?->reserved ?? '0'), 6) : null,
                'source_unit_cost' => $sourceStore ? (string) ($balance?->average_cost ?? '0') : null,
                'source_selling_price' => $sellingPrice,
                'exact' => $identifiers->contains(mb_strtolower($term)),
                'exact_unique' => $uniqueExactProductId === $product->id,
            ];
        })->values(), 'meta' => ['supplier_products_empty' => $supplierProductsEmpty]]);
    }

    private function normalizeArabicTerm(string $value): string
    {
        $normalized = strtr($value, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا',
            'ى' => 'ي', 'ة' => 'ه', 'ؤ' => 'و', 'ئ' => 'ي',
        ]);
        $normalized = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $normalized) ?? $normalized;
        $normalized = preg_replace('/\s+/u', ' ', $normalized) ?? $normalized;

        return trim($normalized);
    }

    private function normalizedNameArExpression(): string
    {
        return "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(products.name_ar, 'أ', 'ا'), 'إ', 'ا'), 'آ', 'ا'), 'ى', 'ي'), 'ة', 'ه'), 'ؤ', 'و'), 'ئ', 'ي')";
    }
}
