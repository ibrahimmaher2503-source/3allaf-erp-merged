<?php

namespace App\Modules\Pricing\Services;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductUnit;
use App\Modules\Customer\Models\Customer;
use App\Modules\Platform\Models\Store;
use App\Modules\Pricing\Enums\PriceVersionState;
use App\Modules\Pricing\Models\CustomerProductPrice;
use App\Modules\Pricing\Models\PriceLine;
use App\Modules\Pricing\Models\PriceList;
use App\Modules\Pricing\Models\ProductPriceOverride;
use App\Modules\Pricing\Models\ProductQuantityPriceRule;
use App\Support\ProductQuantity;
use App\Support\RequestMemo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

final class EffectivePriceResolver
{
    public function __construct(private readonly PriceListResolver $lists) {}

    public function resolve(int $productId, int $storeId, ?Carbon $at = null, ?int $productUnitId = null, ?int $customerId = null, ?string $baseQuantity = null): ?PriceLine
    {
        $at ??= now();
        $qtyKey = $baseQuantity !== null && is_numeric($baseQuantity) && bccomp($baseQuantity, '0', 6) > 0
            ? bcadd($baseQuantity, '0', 6)
            : 'none';
        // One POS request resolves the same line several times (cart, checkout, posting checks).
        // The result is remembered for this request; saving any price record clears it.
        $key = 'pricing.resolved.'.implode(':', [$productId, $storeId, $productUnitId ?? 'base', $customerId ?? 'none', $qtyKey, $at->format('Y-m-d H:i')]);

        return RequestMemo::remember($key, fn (): ?PriceLine => $this->resolveFresh($productId, $storeId, $at, $productUnitId, $customerId, $qtyKey === 'none' ? null : $qtyKey));
    }

    private function resolveFresh(int $productId, int $storeId, \DateTimeInterface $at, ?int $productUnitId, ?int $customerId, ?string $baseQuantity = null): ?PriceLine
    {
        // Store, product and customer are read-only here and repeat for every cart line and
        // POS component, so they are remembered for the current request. Prices are always read fresh.
        $store = RequestMemo::remember('pricing.store.'.$storeId, fn (): ?Store => Store::query()->with(['priceList', 'branch.defaultPriceList'])->find($storeId));
        $product = $this->product($productId);
        if ($store === null || $product === null) {
            return null;
        }

        $unit = $productUnitId === null
            ? $product->productUnits->firstWhere('is_base_unit', true)
            : $product->productUnits->firstWhere('id', $productUnitId);
        if (! $unit instanceof ProductUnit || ! $unit->is_sale_unit) {
            return null;
        }

        $customer = $customerId === null ? null : RequestMemo::remember('pricing.customer.'.$customerId, fn (): ?Customer => Customer::query()->with(['createdStore', 'priceList', 'group.priceList', 'group.parent.priceList'])->find($customerId));
        if ($customer !== null && (int) $customer->createdStore?->company_id !== (int) $store->company_id) {
            $customer = null;
        }

        $special = $customer === null ? null : CustomerProductPrice::query()
            ->where('company_id', $store->company_id)
            ->where('customer_id', $customer->id)
            ->where('product_id', $product->id)
            ->where('product_unit_id', $unit->id)
            ->where('status', 'active')
            ->whereDate('effective_from', '<=', $at)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhereDate('effective_to', '>=', $at))
            ->latest('id')->first();
        if ($special !== null) {
            return $this->line($product, $store, $unit, (string) $special->price, 'customer_special', __('سعر خاص للعميل'), $customer->price_list_id, $special->id, null, $special);
        }

        $standardLine = null;
        if ($customer?->priceList?->isEffective($at) && (int) $customer->priceList->company_id === (int) $store->company_id) {
            $resolved = $this->lists->resolveForUnit($product, $unit, $customer->priceList, $at);
            $standardLine = $this->line($product, $store, $unit, $resolved->finalPrice, 'customer_price_list', str_starts_with(app()->getLocale(), 'ar') ? $customer->priceList->name_ar : $customer->priceList->name_en, $resolved->priceListId, null, $resolved->overrideId ?? $resolved->baseOverrideId, $customer->priceList);
        } else {
            $groupList = $customer?->group?->effectivePriceList($at);
            if ($groupList !== null && (int) $groupList->company_id === (int) $store->company_id) {
                $resolved = $this->lists->resolveForUnit($product, $unit, $groupList, $at);
                $standardLine = $this->line(
                    $product,
                    $store,
                    $unit,
                    $resolved->finalPrice,
                    'customer_group_price_list',
                    str_starts_with(app()->getLocale(), 'ar') ? $groupList->name_ar : $groupList->name_en,
                    $resolved->priceListId,
                    null,
                    $resolved->overrideId ?? $resolved->baseOverrideId,
                    $groupList,
                );
            } elseif ($unit->is_base_unit) {
                $legacy = RequestMemo::remember('pricing.legacy.'.$storeId.'.'.$productId.'.'.$at->format('Y-m-d H:i'),
                    fn (): ?PriceLine => $this->legacyLines([$productId], $storeId, $at)->get($productId));
                if ($legacy !== null) {
                    $standardLine = $this->decorate($legacy, $unit, 'approved_store_price', __('سعر منفذ معتمد'), $legacy->version?->price_list_id, null, null, $legacy);
                }
            }

            if ($standardLine === null) {
                try {
                    $list = $this->lists->listForOutlet($store, $at);
                    $resolved = $this->lists->resolveForUnit($product, $unit, $list, $at);
                    $standardLine = $this->line($product, $store, $unit, $resolved->finalPrice, 'outlet_price_list', str_starts_with(app()->getLocale(), 'ar') ? $list->name_ar : $list->name_en, $resolved->priceListId, null, $resolved->overrideId ?? $resolved->baseOverrideId, $list);
                } catch (\Throwable) {
                    return null;
                }
            }
        }

        if ($baseQuantity !== null && $standardLine !== null && $store->company_id !== null) {
            $tierLine = $this->resolveQuantityTierLine($product, $store, $unit, $at, $baseQuantity, $standardLine);
            if ($tierLine !== null) {
                return $tierLine;
            }
        }

        return $standardLine;
    }

    private function resolveQuantityTierLine(
        Product $product,
        Store $store,
        ProductUnit $unit,
        \DateTimeInterface $at,
        string $baseQuantity,
        PriceLine $standardLine,
    ): ?PriceLine {
        $rules = RequestMemo::remember(
            'pricing.qty-rules.'.$store->company_id.'.'.$product->id,
            fn (): Collection => ProductQuantityPriceRule::query()
                ->with('priceList')
                ->where('company_id', $store->company_id)
                ->where('product_id', $product->id)
                ->active()
                ->orderByDesc('min_quantity')
                ->get(),
        );

        foreach ($rules as $rule) {
            if (bccomp($baseQuantity, (string) $rule->min_quantity, 6) < 0) {
                continue;
            }
            $tierList = $rule->priceList;
            if (! $tierList instanceof PriceList || (int) $tierList->company_id !== (int) $store->company_id || ! $tierList->isEffective($at)) {
                continue;
            }

            try {
                $resolved = $this->lists->resolveForUnit($product, $unit, $tierList, $at);
            } catch (\Throwable) {
                continue;
            }

            // Never raise a customer's price above their already-eligible standard/customer list price.
            if (bccomp($resolved->finalPrice, (string) $standardLine->amount, 4) >= 0) {
                continue;
            }

            $isAr = str_starts_with(app()->getLocale(), 'ar');
            $listName = $isAr ? ($tierList->name_ar ?: $tierList->name_en) : ($tierList->name_en ?: $tierList->name_ar);
            $baseUnit = $product->productUnits->firstWhere('is_base_unit', true)?->unit;
            $baseUnitLabel = $baseUnit ? ($isAr ? $baseUnit->name_ar : $baseUnit->name_en) : '';
            $minDisplay = ProductQuantity::format((string) $rule->min_quantity);
            $label = $isAr
                ? trim("خصم كمية (≥ {$minDisplay} {$baseUnitLabel}) · {$listName}")
                : trim("Volume tier (≥ {$minDisplay} {$baseUnitLabel}) · {$listName}");

            $tierLine = $this->line(
                $product,
                $store,
                $unit,
                $resolved->finalPrice,
                'quantity_tier_price_list',
                $label,
                $resolved->priceListId,
                null,
                $resolved->overrideId ?? $resolved->baseOverrideId,
                $tierList,
            );
            $tierLine->setAttribute('standard_amount', (string) $standardLine->amount);
            $tierLine->setAttribute('tier_min_quantity', (string) $rule->min_quantity);
            $tierLine->setAttribute('tier_rule_id', (int) $rule->id);

            return $tierLine;
        }

        return null;
    }

    /**
     * Pre-loads, for a whole cart, the product cards, approved store price lines and list overrides
     * in a few queries instead of several per line. Results stay identical to per-line resolution.
     *
     * @param  array<int, int>  $productIds
     */
    public function warm(array $productIds, int $storeId, ?Carbon $at = null): void
    {
        $at ??= now();
        $productIds = array_values(array_unique(array_map('intval', $productIds)));
        if ($productIds === []) {
            return;
        }
        $store = RequestMemo::remember('pricing.store.'.$storeId, fn (): ?Store => Store::query()->with(['priceList', 'branch.defaultPriceList'])->find($storeId));
        if ($store === null) {
            return;
        }
        $products = Product::query()->sellable()->with(['productUnits.unit', 'barcodes'])->whereIn('id', $productIds)->get()->keyBy('id');
        $legacy = $this->legacyLines($productIds, $storeId, $at);
        foreach ($productIds as $productId) {
            RequestMemo::put('pricing.product.'.$productId, $products->get($productId));
            RequestMemo::put('pricing.legacy.'.$storeId.'.'.$productId.'.'.$at->format('Y-m-d H:i'), $legacy->get($productId));
        }
        $listIds = [];
        try {
            $listIds[] = $this->lists->listForOutlet($store, $at)->id;
        } catch (\Throwable) {
        }
        $baseId = RequestMemo::remember('pricing.base-list.'.$store->company_id, fn (): ?\App\Modules\Pricing\Models\PriceList => PriceList::query()->where('company_id', $store->company_id)->where('list_number', 0)->first())?->id;
        $listIds[] = $baseId;

        if ($store->company_id !== null) {
            $allRules = ProductQuantityPriceRule::query()
                ->with('priceList')
                ->where('company_id', $store->company_id)
                ->whereIn('product_id', $productIds)
                ->active()
                ->orderByDesc('min_quantity')
                ->get()
                ->groupBy('product_id');

            foreach ($productIds as $productId) {
                $productRules = $allRules->get($productId, collect());
                RequestMemo::put('pricing.qty-rules.'.$store->company_id.'.'.$productId, $productRules);
                foreach ($productRules as $rule) {
                    $listIds[] = (int) $rule->price_list_id;
                }
            }
        }

        $this->lists->warmOverrides((int) $store->company_id, array_filter($listIds), $productIds);
    }

    /**
     * Newest approved, currently effective store price line per product.
     *
     * @param  array<int, int>  $productIds
     * @return Collection<int, PriceLine>
     */
    private function legacyLines(array $productIds, int $storeId, \DateTimeInterface $at): Collection
    {
        return PriceLine::query()
            ->with(['version.priceList', 'product', 'store'])
            ->whereIn('product_id', $productIds)->where('store_id', $storeId)
            ->whereHas('version', fn ($query) => $query->where('state', PriceVersionState::Approved->value)
                ->where(fn ($scope) => $scope->whereNull('effective_from')->orWhere('effective_from', '<=', $at))
                ->where(fn ($scope) => $scope->whereNull('effective_to')->orWhere('effective_to', '>', $at)))
            ->orderByDesc('price_version_id')->get()
            ->unique('product_id')->keyBy('product_id');
    }

    public function isPriced(int $productId, int $storeId, ?Carbon $at = null, ?int $productUnitId = null, ?int $customerId = null): bool
    {
        return $this->resolve($productId, $storeId, $at, $productUnitId, $customerId) !== null;
    }

    /** @param array<int, int> $productIds @return Collection<int, PriceLine> */
    public function resolveForStore(array $productIds, int $storeId, ?Carbon $at = null, ?int $customerId = null, bool $useDefaultSaleUnit = false): Collection
    {
        return collect(array_values(array_unique(array_map('intval', $productIds))))
            ->mapWithKeys(function (int $id) use ($storeId, $at, $customerId, $useDefaultSaleUnit): array {
                $unit = $useDefaultSaleUnit ? $this->product($id)?->defaultSaleUnit() : null;
                if ($useDefaultSaleUnit && $unit === null) {
                    return [];
                }
                $price = $this->resolve($id, $storeId, $at, $unit?->id, $customerId);
                if ($price !== null && $unit !== null) {
                    $price = (clone $price)->setRelation('sellingUnit', $unit);
                }

                return $price === null ? [] : [$id => $price];
            });
    }

    private function product(int $productId): ?Product
    {
        return RequestMemo::remember('pricing.product.'.$productId, fn (): ?Product => Product::query()->sellable()->with(['productUnits.unit', 'barcodes'])->find($productId));
    }

    public function identity(PriceLine $price): string
    {
        return implode(':', [$price->price_source, $price->source_key, $price->product_unit_id, $price->amount, $price->minimum_selling_price]);
    }

    public function lockSource(PriceLine $price): ?Model
    {
        if ($price->price_source === 'quantity_tier_price_list' && $price->tier_rule_id) {
            ProductQuantityPriceRule::query()->lockForUpdate()->find($price->tier_rule_id);
        }

        return match ($price->price_source) {
            'customer_special' => CustomerProductPrice::query()->lockForUpdate()->find($price->customer_product_price_id),
            'approved_store_price' => PriceLine::query()->lockForUpdate()->find($price->getKey()),
            default => $price->product_price_override_id
                ? ProductPriceOverride::query()->lockForUpdate()->find($price->product_price_override_id)
                : Product::query()->lockForUpdate()->find($price->product_id),
        };
    }

    private function line(Product $product, Store $store, ProductUnit $unit, string $amount, string $source, string $label, ?int $priceListId, ?int $specialId, ?int $overrideId, Model $sourceModel): PriceLine
    {
        $line = new PriceLine(['product_id' => $product->id, 'store_id' => $store->id, 'amount' => $amount, 'reference_amount' => $amount, 'open_price_allowed' => (bool) $product->open_price]);
        $line->setRelation('product', $product);
        $line->setRelation('store', $store);

        return $this->decorate($line, $unit, $source, $label, $priceListId, $specialId, $overrideId, $sourceModel);
    }

    private function decorate(PriceLine $line, ProductUnit $unit, string $source, string $label, ?int $priceListId, ?int $specialId, ?int $overrideId, Model $sourceModel): PriceLine
    {
        $line->setAttribute('product_unit_id', $unit->id);
        $line->setAttribute('price_list_id', $priceListId);
        $line->setAttribute('customer_product_price_id', $specialId);
        $line->setAttribute('product_price_override_id', $overrideId);
        $line->setAttribute('minimum_selling_price', $unit->minimum_selling_price);
        $line->setAttribute('price_source', $source);
        $line->setAttribute('price_label', $label);
        $line->setAttribute('source_key', (string) $sourceModel->getKey());
        $line->setAttribute('source_updated_at', optional($sourceModel->updated_at)->toISOString());

        return $line;
    }
}
