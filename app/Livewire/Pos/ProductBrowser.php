<?php

declare(strict_types=1);

namespace App\Livewire\Pos;

use App\Models\User;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductImage;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Pricing\Models\ProductQuantityPriceRule;
use App\Modules\Pricing\Services\EffectivePriceResolver;
use App\Modules\Retail\Actions\PosCartAction;
use App\Modules\Retail\Models\PosOpenOrderLine;
use App\Modules\Retail\Support\PosContextResolver;
use App\Modules\Retail\Support\PosOpenOrderManager;
use App\Modules\Retail\Support\ScaleLabelBarcode;
use App\Support\UserSafeError;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithoutUrlPagination;
use Livewire\WithPagination;

final class ProductBrowser extends Component
{
    use WithoutUrlPagination, WithPagination;

    #[Locked]
    public ?string $orderUuid = null;

    public string $search = '';

    public ?int $categoryId = null;

    public ?int $openFamilyId = null;

    /** @var array<int, int> */
    public array $selectedValues = [];

    public ?int $selectedVariantId = null;

    public string $quantity = '1';

    /** Last add-to-cart refusal; kept as state because Livewire drops the error bag on the next request. */
    public string $selectionError = '';

    public int $cartRevision = 0;

    public function mount(?string $orderUuid = null): void
    {
        Gate::authorize('pos_sales.view');
        $this->orderUuid = $orderUuid;
    }

    #[On('pos-cart-updated')]
    public function refreshProducts(): void
    {
        $this->cartRevision++;
    }

    public function submitSearch(PosCartAction $cart, ?string $term = null, bool $allowPrefix = true): string
    {
        Gate::authorize('pos_sales.view');
        $this->search = trim($term ?? $this->search);
        $this->selectionError = '';
        $this->resetPage('posProductsPage');

        // Without a terminator, only a complete numeric barcode can add an item.
        if ($this->search !== '' && ($allowPrefix || preg_match('/\A\d{8,14}\z/', $this->search) === 1)
            && $this->scanToCart($this->search, $cart, $allowPrefix)) {
            $this->search = '';
        }

        return $this->search;
    }

    /**
     * Adds the scanned product without making the cashier pick it from the results: an exact
     * item code, model number or barcode, else (with Enter) the single product whose barcode or
     * item code starts with the scanned text, else a scale label. A product with options opens
     * its option picker. Returns true when the scan was handled (added, opened or refused).
     */
    private function scanToCart(string $term, PosCartAction $cart, bool $allowPrefix): bool
    {
        $match = $this->uniqueProduct(fn ($query) => $query->where('item_code', $term)->orWhere('model_number', $term)
            ->orWhereHas('barcodes', fn ($barcodes) => $barcodes->active()->where('barcode', $term)));
        if ($match === false && $allowPrefix) {
            $prefix = addcslashes($term, '%_\\').'%';
            $match = $this->uniqueProduct(fn ($query) => $query->where('item_code', 'like', $prefix)
                ->orWhereHas('barcodes', fn ($barcodes) => $barcodes->active()->where('barcode', 'like', $prefix)));
        }
        if ($match instanceof Product) {
            if ($match->has_variations) {
                $this->openFamily((int) $match->id);

                return true;
            }
            $this->addToCart((int) $match->id, $cart, expectedItemCode: $match->item_code);

            return true;
        }
        if ($match === null) {
            return false; // several products match: leave the results for the cashier
        }

        return $this->addScaleLabel($term, $cart);
    }

    /**
     * @param  \Closure(Builder<Product>): mixed  $criteria
     * @return Product|false|null the product, false when none matches, null when several match
     */
    private function uniqueProduct(\Closure $criteria): Product|false|null
    {
        // Active simple products, variation SKUs and families (a family opens its option picker).
        $matches = Product::query()->where('status', 'active')
            ->where($criteria)->limit(2)->get(['id', 'item_code', 'has_variations', 'parent_product_id']);

        return match ($matches->count()) {
            0 => false,
            1 => $matches->first(),
            default => null,
        };
    }

    /**
     * A weighed item's label (e.g. 2000001016473 = PLU 1, 1.647 kg) is not a product barcode;
     * it is read with the scale's barcode settings and added with its weight.
     * Returns true when the code was a scale label (added, or refused with a message).
     */
    private function addScaleLabel(string $code, PosCartAction $cart): bool
    {
        /** @var User $user */
        $user = auth()->user();
        $context = app(PosContextResolver::class)->resolve($user);
        if (! $context->isReady() || $context->store === null) {
            return false;
        }
        $this->selectionError = '';
        try {
            $line = ScaleLabelBarcode::resolve($code, (int) $context->store->id, $context->store->company_id === null ? null : (int) $context->store->company_id);
            if ($line === null) {
                return false;
            }
            Gate::authorize('pos_sales.create');
            $cart->add(request(), $user, $line['product_id'], $line['quantity'], $line['product_unit_id']);
        } catch (\Throwable $exception) {
            $this->selectionError = (string) UserSafeError::message($exception);

            return true;
        }
        $this->dispatch('pos-product-added');
        $this->dispatch('notify', message: __('Weighed item added: :quantity', ['quantity' => $line['quantity']]));
        $this->dispatch('pos-product-search-focus');

        return true;
    }

    public bool $showAllProducts = false;

    public function chooseCategory(?int $id): void
    {
        Gate::authorize('pos_sales.view');
        $this->categoryId = $id;
        $this->showAllProducts = false;
        $this->selectionError = '';
        $this->resetPage('posProductsPage');
    }

    public function browseAllProducts(): void
    {
        Gate::authorize('pos_sales.view');
        $this->categoryId = null;
        $this->showAllProducts = true;
        $this->selectionError = '';
        $this->resetPage('posProductsPage');
    }

    public function clearSearch(): void
    {
        Gate::authorize('pos_sales.view');
        $this->search = '';
        $this->selectionError = '';
        $this->resetPage('posProductsPage');
        $this->dispatch('pos-product-search-focus');
    }

    public function openFamily(int $familyId, ?int $variantId = null): void
    {
        Gate::authorize('pos_sales.view');
        $family = Product::query()->whereNull('parent_product_id')->where('has_variations', true)->where('status', 'active')->findOrFail($familyId);
        $this->openFamilyId = $family->id;
        $this->selectedValues = [];
        $this->selectedVariantId = null;
        $this->selectionError = '';
        $this->quantity = '1';
        if ($variantId) {
            $variant = $family->variants()->with('variantValues')->findOrFail($variantId);
            foreach ($variant->variantValues as $selection) {
                $this->selectedValues[$selection->product_option_group_id] = $selection->product_option_value_id;
            }
            $this->selectedVariantId = $variant->id;
        }
    }

    public function selectValue(int $familyId, int $groupId, int $valueId): void
    {
        Gate::authorize('pos_sales.view');
        if ($familyId !== $this->openFamilyId) {
            return;
        }
        $family = Product::query()->with(['familyOptionGroups.values', 'variants.variantValues'])->findOrFail($familyId);
        $group = $family->familyOptionGroups->find($groupId);
        if (! $group?->values->contains('id', $valueId)) {
            return;
        }

        $this->selectedValues[$groupId] = $valueId;
        $this->selectionError = '';
        $this->selectedVariantId = null;
        if (count($this->selectedValues) !== $family->familyOptionGroups->count()) {
            return;
        }
        $selected = collect($this->selectedValues)->sortKeys();
        $match = $family->variants->where('status', 'active')->first(function (Product $variant) use ($selected): bool {
            $values = $variant->variantValues->pluck('product_option_value_id', 'product_option_group_id')->sortKeys();

            return $values->all() === $selected->all();
        });
        $this->selectedVariantId = $match?->id;
    }

    public function addProduct(int $productId, PosCartAction $cart, ?string $itemCode = null): bool
    {
        Gate::authorize('pos_sales.create');
        if ($itemCode === null || $itemCode === '') {
            $this->selectionError = (string) __('Refresh the POS and select the product again.');

            return false;
        }

        return $this->addToCart($productId, $cart, expectedItemCode: $itemCode);
    }

    private function addToCart(int $productId, PosCartAction $cart, string $quantity = '1', ?string $expectedItemCode = null): bool
    {
        Gate::authorize('pos_sales.create');
        $this->selectionError = '';
        /** @var User $user */ $user = auth()->user();
        $context = app(PosContextResolver::class)->resolve($user);
        if (! $context->isReady()) {
            $this->selectionError = (string) ($context->disabledReason ?? __('POS is not ready for selling.'));

            return false;
        }
        try {
            $cart->add(request(), $user, $productId, $quantity, expectedOrderUuid: $this->orderUuid, expectedItemCode: $expectedItemCode);
            $this->dispatch('pos-product-added');
            $this->dispatch('notify', message: $expectedItemCode === null
                ? __('Product added to cart.')
                : __('Product :code added to cart.', ['code' => $expectedItemCode]));
            $this->dispatch('pos-product-search-focus');
            $this->openFamilyId = null;
            $this->selectedVariantId = null;
            $this->quantity = '1';

            return true;
        } catch (\Throwable $exception) {
            $message = UserSafeError::message($exception);
            $this->selectionError = $expectedItemCode === null
                ? $message
                : __('Product :code — :message', ['code' => $expectedItemCode, 'message' => $message]);

            return false;
        }
    }

    public function addSelected(PosCartAction $cart, ?int $productId, ?string $itemCode = null): void
    {
        if ($productId === null || $productId !== $this->selectedVariantId) {
            $this->selectionError = (string) (__('Choose one value from every option group.'));

            return;
        }
        $this->addToCart($productId, $cart, $this->quantity, expectedItemCode: $itemCode);
    }

    public function render(EffectivePriceResolver $prices, PosContextResolver $contextResolver): View
    {
        /** @var User $user */ $user = auth()->user();
        $context = $contextResolver->resolve($user);
        $store = $context->store;
        $stockStore = $context->stockStore;
        $query = Product::query()->active()->familiesAndSimple()->with('images.attachment')->orderBy('item_code')->orderBy('id');
        if ($this->categoryId && trim($this->search) === '') {
            $query->where('category_id', $this->categoryId);
        }
        if (trim($this->search) !== '') {
            $raw = trim($this->search);
            $normalized = $this->normalizeArabicSearch($raw);
            $prefix = addcslashes($raw, '%_\\').'%';
            $contains = '%'.addcslashes($raw, '%_\\').'%';
            $normalizedPrefix = addcslashes($normalized, '%_\\').'%';
            $normalizedContains = '%'.addcslashes($normalized, '%_\\').'%';
            $normalizedNameSql = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(products.name_ar, 'أ', 'ا'), 'إ', 'ا'), 'آ', 'ا'), 'ى', 'ي'), 'ة', 'ه'), 'ؤ', 'و'), 'ئ', 'ي')";
            $tokens = $normalized === ''
                ? []
                : array_slice(array_values(array_filter(explode(' ', $normalized), static fn (string $token): bool => $token !== '')), 0, 6);

            $query->where(function ($q) use ($prefix, $contains, $normalizedPrefix, $normalizedContains, $normalizedNameSql, $tokens): void {
                $q->where('item_code', 'like', $prefix)
                    ->orWhere('item_code', 'like', $normalizedPrefix)
                    ->orWhere('model_number', 'like', $prefix)
                    ->orWhere('name_ar', 'like', $contains)
                    ->orWhere('name_en', 'like', $contains)
                    ->orWhereRaw($normalizedNameSql.' LIKE ?', [$normalizedContains])
                    ->orWhereHas('barcodes', fn ($b) => $b->active()->where(fn ($code) => $code->where('barcode', 'like', $prefix)->orWhere('barcode', 'like', $normalizedContains)))
                    ->orWhereHas('variants', fn ($v) => $v->where('item_code', 'like', $prefix)->orWhere('model_number', 'like', $prefix)->orWhereHas('barcodes', fn ($b) => $b->active()->where('barcode', 'like', $prefix))->orWhereHas('variantValues.value', fn ($value) => $value->where('name_ar', 'like', $contains)->orWhere('name_en', 'like', $contains)));

                if (count($tokens) > 1) {
                    $q->orWhere(function ($allTokens) use ($normalizedNameSql, $tokens): void {
                        foreach ($tokens as $token) {
                            $allTokens->whereRaw($normalizedNameSql.' LIKE ?', ['%'.addcslashes($token, '%_\\').'%']);
                        }
                    });
                }
            });
        }
        $showCategories = $this->categoryId === null && ! $this->showAllProducts && trim($this->search) === '';
        $productPage = $showCategories ? null : $query->simplePaginate(24, pageName: 'posProductsPage');
        $products = $productPage?->getCollection() ?? collect();
        $simpleIds = $products->where('has_variations', false)->pluck('id');
        $simpleStock = $stockStore ? StockBalance::query()->where('store_id', $stockStore->id)->whereIn('product_id', $simpleIds)->get()->keyBy('product_id') : collect();
        $order = app(PosOpenOrderManager::class)->active(request(), $user, $context, false);
        $cartLines = $order?->lines()->get(['product_id', 'quantity', 'draft_payload'])->mapWithKeys(fn (PosOpenOrderLine $line): array => [
            $line->product_id => ['quantity' => $line->quantity, 'product_unit_id' => $line->draft_payload['product_unit_id'] ?? null],
        ]) ?? collect(request()->session()->get('pos.cart', []))->keyBy('product_id');
        $familyIds = $products->where('has_variations', true)->pluck('id');
        $familyVariants = Product::query()->whereIn('parent_product_id', $familyIds)->where('status', 'active')->get(['id', 'parent_product_id']);
        $drawer = $this->openFamilyId && $store
            ? Product::query()->with(['images.attachment', 'familyOptionGroups.values', 'variants' => fn ($q) => $q->with(['images.attachment', 'barcodes', 'variantValues.group', 'variantValues.value'])->orderBy('variant_sort_order')])->find($this->openFamilyId)
            : null;
        $displayPrices = collect();
        $quantityTierBadges = collect();
        if ($store !== null) {
            $productIds = $simpleIds->concat($familyVariants->pluck('id'))->concat($drawer?->variants->pluck('id') ?? [])->all();
            $at = Carbon::instance(now());
            $customerId = $order === null ? request()->session()->get('pos.customer_id') : $order->customer_id;
            $prices->warm($productIds, $store->id, $at);
            $displayPrices = $prices->resolveForStore($productIds, $store->id, $at, $customerId ? (int) $customerId : null, useDefaultSaleUnit: true);
            if ($store->company_id !== null && $simpleIds->isNotEmpty()) {
                $quantityTierBadges = ProductQuantityPriceRule::query()
                    ->with('priceList:id,name_ar,name_en')
                    ->where('company_id', $store->company_id)
                    ->whereIn('product_id', $simpleIds)
                    ->active()
                    ->orderBy('min_quantity')
                    ->get()
                    ->groupBy('product_id')
                    ->map(static fn ($group) => $group->first());
            }
        }
        $familyRanges = $familyVariants->groupBy('parent_product_id')->map(function ($variants) use ($displayPrices): ?object {
            $amounts = $variants->map(fn (Product $variant): mixed => $displayPrices->get($variant->id)?->amount)->filter()->values();

            return $amounts->isEmpty() ? null : (object) ['min_price' => $amounts->sort(fn ($a, $b): int => bccomp((string) $a, (string) $b, 4))->first(), 'max_price' => $amounts->sort(fn ($a, $b): int => bccomp((string) $b, (string) $a, 4))->first()];
        })->filter();
        $familyStock = $stockStore ? DB::table('stock_balances')->join('products', 'products.id', '=', 'stock_balances.product_id')->whereIn('products.parent_product_id', $familyIds)->where('stock_balances.store_id', $stockStore->id)->whereRaw('(stock_balances.on_hand - stock_balances.reserved) > 0')->pluck('products.parent_product_id')->flip() : collect();
        $familyChildImages = ProductImage::query()->with(['attachment', 'product:id,parent_product_id'])->where('status', 'active')->whereHas('product', fn ($q) => $q->whereIn('parent_product_id', $familyIds)->where('status', 'active'))->orderByRaw("CASE WHEN role = 'main' THEN 0 ELSE 1 END")->orderBy('sort_order')->get()->groupBy(fn (ProductImage $image) => $image->product?->parent_product_id)->map->first();
        $drawerStock = collect();
        $optionAvailability = [];
        if ($drawer !== null && $stockStore !== null) {
            $drawerStock = StockBalance::query()->where('store_id', $stockStore->id)->whereIn('product_id', $drawer->variants->pluck('id'))->get()->keyBy('product_id');
            foreach ($drawer->familyOptionGroups as $group) {
                foreach ($group->values as $value) {
                    $optionAvailability[$group->id][$value->id] = $drawer->variants->contains(function (Product $variant) use ($group, $value, $displayPrices, $drawerStock): bool {
                        if ($variant->status !== 'active' || ! $displayPrices->has($variant->id)) {
                            return false;
                        }
                        $stock = $drawerStock->get($variant->id);
                        if (! $stock || bccomp(bcsub((string) $stock->on_hand, (string) $stock->reserved, 6), '0', 6) <= 0) {
                            return false;
                        }
                        $values = $variant->variantValues->pluck('product_option_value_id', 'product_option_group_id');
                        if ((int) $values->get($group->id) !== $value->id) {
                            return false;
                        }
                        foreach ($this->selectedValues as $selectedGroup => $selectedValue) {
                            if ((int) $selectedGroup !== $group->id && (int) $values->get((int) $selectedGroup) !== (int) $selectedValue) {
                                return false;
                            }
                        }

                        return true;
                    });
                }
            }
        }
        $categories = Category::query()->active()->whereHas('products', fn ($q) => $q->active()->familiesAndSimple())->orderBy('sort_order')->orderBy('id')->get();

        return view('livewire.pos.product-browser', compact('context', 'store', 'products', 'productPage', 'categories', 'showCategories', 'displayPrices', 'quantityTierBadges', 'simpleStock', 'cartLines', 'familyRanges', 'familyStock', 'familyChildImages', 'drawer', 'drawerStock', 'optionAvailability'));
    }

    private function normalizeArabicSearch(string $value): string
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
}
