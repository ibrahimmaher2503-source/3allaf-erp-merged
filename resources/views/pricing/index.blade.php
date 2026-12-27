<?php

use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Platform\Models\Store;
use App\Modules\Platform\Support\DefaultOperatingContext;
use App\Modules\Pricing\Actions\ApprovePriceProposalAction;
use App\Modules\Pricing\Actions\CreatePriceProposalAction;
use App\Modules\Pricing\Actions\ImportPriceProposalsAction;
use App\Modules\Pricing\Actions\SubmitPriceProposalAction;
use App\Modules\Pricing\Enums\PriceVersionState;
use App\Modules\Pricing\Models\PriceLine;
use App\Modules\Pricing\Models\PriceVersion;
use App\Modules\Pricing\Services\EffectivePriceResolver;
use App\Support\HumanName;
use App\Support\RequestMemo;
use App\Support\UserSafeError;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Selling prices')] class extends Component
{
    use WithPagination;

    private const MODES = ['workspace', 'versions', 'unpriced', 'history'];

    public string $mode = 'workspace';

    public string $search = '';

    public string $productSearch = '';

    public string $statusFilter = 'all';

    public string $storeFilter = 'all';

    public string $effectiveFrom = '';

    public string $effectiveTo = '';

    public int $perPage = 12;

    public string $sort = 'id';

    public string $direction = 'desc';

    public bool $showImportForm = false;

    public string $importCsv = "item_code,store_code,amount,effective_from,source_reference\n";

    public ?int $compareVersionId = null;

    public bool $showDiffModal = false;

    public array $form = [
        'price_list_code' => 'LOCAL-RETAIL',
        'price_list_name_ar' => 'قائمة أسعار البيع',
        'price_list_name_en' => 'Retail price list',
        'product_id' => '',
        'store_id' => '',
        'amount' => '',
        'reference_amount' => '',
        'open_price_minimum' => '',
        'open_price_maximum' => '',
        'source_type' => 'product_card',
        'source_reference' => '',
        'effective_from' => '',
        'effective_to' => '',
        'reason_text' => '',
        'open_price_allowed' => false,
    ];

    public function mount(?string $mode = null): void
    {
        Gate::authorize('pricing_labels.view');
        $this->mode = $mode ?? 'workspace';
        abort_unless(in_array($this->mode, self::MODES, true), 404);

        $actor = $this->actor();
        $defaultOutlet = app(DefaultOperatingContext::class)->sellingOutlet($actor);
        $this->storeFilter = $defaultOutlet === null ? 'all' : (string) $defaultOutlet->id;
        $this->form['store_id'] = (string) (
            $defaultOutlet?->id
            ?? Store::query()->visibleTo($actor)->where('status', 'active')->where('type', 'selling')->orderBy('code')->value('id')
            ?? ''
        );
    }

    public function updatingSearch(string $value): void
    {
        $this->search = Str::limit($value, 100, '');
        $this->resetPage();
        $this->resetPage('unpriced_page');
    }

    public function updatingProductSearch(string $value): void
    {
        $this->productSearch = Str::limit($value, 100, '');
    }

    public function updatingStatusFilter(): void
    {
        $this->resetPage();
    }

    public function updatedStoreFilter(): void
    {
        $this->resetPage();
        $this->resetPage('unpriced_page');
    }

    public function updatedEffectiveFrom(): void
    {
        $this->resetPage();
    }

    public function updatedEffectiveTo(): void
    {
        $this->resetPage();
    }

    public function sortBy(string $column): void
    {
        abort_unless(in_array($column, ['id', 'effective_from', 'approved_at'], true), 422);
        $this->direction = $this->sort === $column && $this->direction === 'desc' ? 'asc' : 'desc';
        $this->sort = $column;
        $this->resetPage();
    }

    public function updatedPerPage(): void
    {
        abort_unless(in_array($this->perPage, [12, 24, 48], true), 422);
        $this->resetPage();
    }

    public function resetFilters(): void
    {
        $this->search = '';
        $this->statusFilter = 'all';
        $this->storeFilter = (string) (app(DefaultOperatingContext::class)->sellingOutlet($this->actor())?->id ?? 'all');
        $this->effectiveFrom = '';
        $this->effectiveTo = '';
        $this->resetPage();
        $this->resetPage('unpriced_page');
    }

    public function selectProductForEdit(int $productId, ?int $storeId = null): void
    {
        Gate::authorize('pricing_labels.create');
        $this->resetValidation();
        $this->resetErrorBag('proposal');
        $this->productSearch = '';
        $this->form['product_id'] = (string) $productId;
        if ($storeId !== null) {
            $this->form['store_id'] = (string) $storeId;
        }
        $this->form['amount'] = '';
        $this->form['effective_from'] = '';
        $this->form['effective_to'] = '';
        $this->form['reason_text'] = '';
        if ($this->mode === 'unpriced') {
            $this->mode = 'workspace';
        }
        $this->dispatch('pricing-focus-amount');
    }

    public function openImportForm(): void
    {
        Gate::authorize('pricing_labels.create');
        Gate::authorize('pricing_labels.submit');
        $this->resetValidation();
        $this->resetErrorBag('importCsv');
        $this->showImportForm = true;
    }

    public function importProposals(): void
    {
        Gate::authorize('pricing_labels.create');
        Gate::authorize('pricing_labels.submit');
        $data = $this->validate([
            'importCsv' => ['required', 'string', 'max:100000'],
        ]);

        try {
            DB::transaction(function () use ($data): void {
                $versions = app(ImportPriceProposalsAction::class)->execute(
                    csv: $data['importCsv'],
                    priceListCode: 'LOCAL-RETAIL',
                    priceListNameAr: 'قائمة أسعار البيع',
                    priceListNameEn: 'Retail price list',
                );
                $submit = app(SubmitPriceProposalAction::class);
                foreach ($versions as $version) {
                    $submit->execute($version);
                }
            });
            RequestMemo::forget('pricing.');
        } catch (AuthorizationException) {
            $this->addError('importCsv', __('Unable to complete the request. Please review the data and try again.'));

            return;
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $messages) {
                foreach ($messages as $message) {
                    $this->addError('importCsv', (string) $message);
                }
            }

            return;
        } catch (Throwable $exception) {
            $this->addError('importCsv', UserSafeError::message($exception));

            return;
        }

        $this->showImportForm = false;
        $this->resetPage();
        session()->flash('status', str_starts_with(app()->getLocale(), 'ar')
            ? 'تم استيراد وتطبيق الأسعار فورًا بنجاح.'
            : 'Prices imported and applied immediately.');
    }

    public function openDiff(int $versionId): void
    {
        Gate::authorize('pricing_labels.view');
        $this->compareVersionId = $versionId;
        $this->showDiffModal = true;
    }

    public function closeDiff(): void
    {
        $this->showDiffModal = false;
        $this->compareVersionId = null;
    }

    public function updatedShowDiffModal(bool $value): void
    {
        if (! $value) {
            $this->compareVersionId = null;
        }
    }

    public function saveProposal(): void
    {
        Gate::authorize('pricing_labels.create');
        Gate::authorize('pricing_labels.submit');
        $this->resetErrorBag('proposal');
        $isArabic = str_starts_with(app()->getLocale(), 'ar');

        $rules = [
            'form.price_list_code' => ['required', 'string', 'max:80', 'regex:/^[A-Za-z0-9_-]+$/'],
            'form.price_list_name_ar' => ['required', 'string', 'max:255'],
            'form.price_list_name_en' => ['required', 'string', 'max:255'],
            'form.product_id' => ['required', 'integer', 'exists:products,id'],
            'form.store_id' => ['required', 'integer', Rule::exists('stores', 'id')->where(fn ($query) => $query->whereIn('id', Store::query()->visibleTo($this->actor())->select('id')))],
            'form.amount' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'form.reference_amount' => ['nullable', 'numeric', 'gte:0', 'decimal:0,3', 'required_if:form.open_price_allowed,true'],
            'form.open_price_minimum' => ['nullable', 'numeric', 'gte:0', 'decimal:0,4', 'required_if:form.open_price_allowed,true'],
            'form.open_price_maximum' => array_values(array_filter([
                'nullable',
                'numeric',
                'gte:0',
                'decimal:0,4',
                'required_if:form.open_price_allowed,true',
                filled($this->form['open_price_minimum'] ?? null) ? 'gte:form.open_price_minimum' : null,
            ])),
            'form.source_type' => ['required', Rule::in(['product_card', 'import', 'purchase_context', 'branch_exception'])],
            'form.source_reference' => ['nullable', 'string', 'max:120'],
            'form.effective_from' => ['nullable', 'date'],
            'form.effective_to' => array_values(array_filter([
                'nullable',
                'date',
                filled($this->form['effective_from'] ?? null) ? 'after:form.effective_from' : null,
            ])),
            'form.reason_text' => ['nullable', 'string', 'max:1000', 'required_if:form.source_type,branch_exception'],
            'form.open_price_allowed' => ['boolean'],
        ];

        $attributes = [
            'form.product_id' => $isArabic ? 'المنتج' : 'product',
            'form.store_id' => $isArabic ? 'المتجر' : 'store',
            'form.amount' => $isArabic ? 'سعر البيع الجديد' : 'new selling price',
            'form.effective_from' => $isArabic ? 'تاريخ البداية' : 'effective from',
            'form.effective_to' => $isArabic ? 'تاريخ الانتهاء' : 'effective to',
            'form.reference_amount' => $isArabic ? 'السعر المرجعي' : 'reference amount',
            'form.open_price_minimum' => $isArabic ? 'الحد الأدنى' : 'open-price minimum',
            'form.open_price_maximum' => $isArabic ? 'الحد الأقصى' : 'open-price maximum',
            'form.reason_text' => $isArabic ? 'سبب التغيير' : 'reason',
        ];

        $data = $this->validate($rules, [], $attributes);

        $product = Product::query()->sellable()->find((int) $data['form']['product_id']);
        if ($product === null) {
            $this->addError('form.product_id', __('The selected product is not available for pricing.'));

            return;
        }

        $store = Store::query()->visibleTo($this->actor())->where('status', 'active')->find((int) $data['form']['store_id']);
        if ($store === null) {
            $this->addError('form.store_id', __('The selected store is not available.'));

            return;
        }

        try {
            $version = DB::transaction(function () use ($product, $store, $data): PriceVersion {
                $created = app(CreatePriceProposalAction::class)->execute(
                    product: $product,
                    store: $store,
                    priceListCode: $data['form']['price_list_code'],
                    priceListNameAr: $data['form']['price_list_name_ar'],
                    priceListNameEn: $data['form']['price_list_name_en'],
                    amount: (string) $data['form']['amount'],
                    sourceType: $data['form']['source_type'],
                    sourceReference: $data['form']['source_reference'] ?: null,
                    effectiveFrom: $data['form']['effective_from'] ?: null,
                    effectiveTo: $data['form']['effective_to'] ?: null,
                    reasonText: $data['form']['reason_text'] ?: null,
                    referenceAmount: filled($data['form']['reference_amount'] ?? null) ? (string) $data['form']['reference_amount'] : null,
                    openPriceAllowed: (bool) $data['form']['open_price_allowed'],
                    openPriceMinimum: filled($data['form']['open_price_minimum'] ?? null) ? (string) $data['form']['open_price_minimum'] : null,
                    openPriceMaximum: filled($data['form']['open_price_maximum'] ?? null) ? (string) $data['form']['open_price_maximum'] : null,
                );

                return app(SubmitPriceProposalAction::class)->execute($created);
            });
            RequestMemo::forget('pricing.');
        } catch (AuthorizationException) {
            $this->addError('proposal', __('Unable to complete the request. Please review the data and try again.'));

            return;
        } catch (ValidationException $exception) {
            $fieldMap = ['amount', 'source_type', 'reason_text', 'effective_from', 'effective_to'];
            foreach ($exception->errors() as $key => $messages) {
                $target = in_array($key, $fieldMap, true) ? 'form.'.$key : 'proposal';
                foreach ($messages as $message) {
                    $this->addError($target, (string) $message);
                }
            }

            return;
        } catch (Throwable $exception) {
            $this->addError('proposal', UserSafeError::message($exception));

            return;
        }

        $productName = HumanName::name($product);
        $formattedAmount = number_format((float) $data['form']['amount'], 2);

        $this->form['product_id'] = '';
        $this->form['amount'] = '';
        $this->form['reference_amount'] = '';
        $this->form['open_price_minimum'] = '';
        $this->form['open_price_maximum'] = '';
        $this->form['source_reference'] = '';
        $this->form['effective_from'] = '';
        $this->form['effective_to'] = '';
        $this->form['reason_text'] = '';
        $this->form['open_price_allowed'] = false;
        $this->productSearch = '';
        $this->resetPage();

        if ($version->effective_from !== null && $version->effective_from->isFuture()) {
            session()->flash('status', $isArabic
                ? 'تم حفظ السعر المجدول لـ «'.$productName.'» بنجاح (يبدأ في '.$version->effective_from->format('Y-m-d H:i').').'
                : 'Scheduled price saved for '.$productName.' (starts '.$version->effective_from->format('Y-m-d H:i').').');
        } else {
            session()->flash('status', $isArabic
                ? 'تم تغيير وتطبيق سعر «'.$productName.'» إلى '.$formattedAmount.' ج.م فورًا.'
                : 'Price for '.$productName.' updated and applied immediately ('.$formattedAmount.').');
        }
    }

    public function submitProposal(int $versionId): void
    {
        $this->approveProposal($versionId, submit: true);
    }

    public function approveProposal(int $versionId, bool $submit = false): void
    {
        $this->resetErrorBag('approval');
        session()->forget('status');

        try {
            $submit
                ? app(SubmitPriceProposalAction::class)->execute($this->scopedVersion($versionId))
                : app(ApprovePriceProposalAction::class)->execute($this->scopedVersion($versionId), direct: true);
            RequestMemo::forget('pricing.');
            session()->flash('status', str_starts_with(app()->getLocale(), 'ar')
                ? 'تم تفعيل السعر فورًا.'
                : 'Price activated immediately.');
        } catch (AuthorizationException) {
            $this->addError('approval', __('Unable to complete the request. Please review the data and try again.'));
        } catch (ValidationException $exception) {
            $message = collect($exception->errors())->flatten()->first();
            $this->addError('approval', (string) ($message ?? __('Unable to complete the request. Please review the data and try again.')));
        } catch (Throwable $exception) {
            $this->addError('approval', UserSafeError::message($exception));
        }
    }

    private function actor(): User
    {
        $actor = request()->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    private function scopedVersion(int $versionId): PriceVersion
    {
        $actor = $this->actor();

        return PriceVersion::query()
            ->whereHas('lines', fn ($lines) => $lines->whereIn('store_id', Store::query()->visibleTo($actor)->select('id')))
            ->findOrFail($versionId);
    }

    public function render(): mixed
    {
        abort_unless(in_array($this->mode, self::MODES, true), 404);
        /** @var User $user */
        $user = $this->actor();
        $isArabic = str_starts_with(app()->getLocale(), 'ar');
        $selectedStoreId = $this->storeFilter === 'all' ? null : (int) $this->storeFilter;
        abort_if($selectedStoreId !== null && ! Store::query()->visibleTo($user)->whereKey($selectedStoreId)->exists(), 404);

        $visibleStoreIds = Store::query()->visibleTo($user)->select('id');
        $stores = Store::query()->visibleTo($user)->where('status', 'active')->where('type', 'selling')->orderBy('code')->get(['id', 'code', 'name_ar', 'name_en']);
        if ($this->form['store_id'] === '' && $stores->count() === 1) {
            $this->form['store_id'] = (string) $stores->first()->id;
        }

        $query = PriceVersion::query()
            ->whereHas('lines', fn ($lines) => $lines->whereIn('store_id', $visibleStoreIds)
                ->when($selectedStoreId !== null, fn ($scope) => $scope->where('store_id', $selectedStoreId)))
            ->with(['priceList', 'lines' => fn ($lines) => $lines->whereIn('store_id', $visibleStoreIds)->with(['product', 'store'])]);

        if ($this->statusFilter !== 'all') {
            $query->where('state', $this->statusFilter);
        }
        if ($this->search !== '') {
            $term = '%'.$this->search.'%';
            $query->where(function ($scope) use ($term): void {
                $scope->whereHas('priceList', fn ($list) => $list->where('code', 'like', $term))
                    ->orWhereHas('lines.product', fn ($product) => $product->where('item_code', 'like', $term)->orWhere('name_en', 'like', $term)->orWhere('name_ar', 'like', $term));
            });
        }
        if ($this->effectiveFrom !== '') {
            $query->where(fn ($dates) => $dates->whereNull('effective_to')->orWhereDate('effective_to', '>=', $this->effectiveFrom));
        }
        if ($this->effectiveTo !== '') {
            $query->where(fn ($dates) => $dates->whereNull('effective_from')->orWhereDate('effective_from', '<=', $this->effectiveTo));
        }

        abort_unless(in_array($this->perPage, [12, 24, 48], true), 422);
        abort_unless(in_array($this->sort, ['id', 'effective_from', 'approved_at'], true) && in_array($this->direction, ['asc', 'desc'], true), 422);

        $versions = $this->mode !== 'unpriced'
            ? $query->orderBy($this->sort, $this->direction)->orderBy('id', $this->direction)->paginate($this->perPage)
            : new LengthAwarePaginator([], 0, $this->perPage);

        $products = collect();
        if ($user->can('pricing_labels.create')) {
            $nameSortColumn = $isArabic ? 'name_ar' : 'name_en';
            $productQuery = Product::query()->sellable();
            if ($this->productSearch !== '') {
                $term = '%'.$this->productSearch.'%';
                $selectedProductId = filled($this->form['product_id']) ? (int) $this->form['product_id'] : null;
                $productQuery->where(function ($scope) use ($term, $selectedProductId): void {
                    $scope->where('name_ar', 'like', $term)
                        ->orWhere('name_en', 'like', $term)
                        ->orWhere('item_code', 'like', $term);
                    if ($selectedProductId !== null) {
                        $scope->orWhere('products.id', $selectedProductId);
                    }
                });
            }
            $products = $productQuery->orderBy($nameSortColumn)->orderBy('item_code')->limit(250)->get(['id', 'item_code', 'name_ar', 'name_en', 'sale_price', 'parent_product_id']);
        }

        $selectedProduct = filled($this->form['product_id'])
            ? ($products->firstWhere('id', (int) $this->form['product_id']) ?? Product::query()->sellable()->find((int) $this->form['product_id'], ['id', 'item_code', 'name_ar', 'name_en', 'sale_price']))
            : null;
        $selectedCurrentPrice = null;
        if ($selectedProduct !== null && filled($this->form['store_id'])) {
            $resolvedLine = app(EffectivePriceResolver::class)->resolve($selectedProduct->id, (int) $this->form['store_id']);
            $selectedCurrentPrice = $resolvedLine?->amount ?? $selectedProduct->sale_price;
        }

        $unpricedQuery = Product::query()->sellable()->where(fn ($q) => $q->whereNull('sale_price')->orWhere('sale_price', '<=', 0));
        if ($this->search !== '') {
            $term = '%'.$this->search.'%';
            $unpricedQuery->where(function ($q) use ($term): void {
                $q->where('item_code', 'like', $term)
                    ->orWhere('name_en', 'like', $term)
                    ->orWhere('name_ar', 'like', $term);
            });
        }
        $unpricedProducts = $unpricedQuery->orderBy($isArabic ? 'name_ar' : 'name_en')->orderBy('item_code')->paginate(12, ['id', 'item_code', 'name_ar', 'name_en'], 'unpriced_page')->withQueryString();

        $scopedStoreIds = Store::query()->visibleTo($user)
            ->when($selectedStoreId !== null, fn ($scope) => $scope->whereKey($selectedStoreId))
            ->select('id');
        $activePriceCount = PriceLine::query()
            ->whereIn('store_id', $scopedStoreIds)
            ->whereHas('version', fn ($v) => $v->where('state', PriceVersionState::Approved->value)
                ->where(fn ($s) => $s->whereNull('effective_from')->orWhere('effective_from', '<=', now()))
                ->where(fn ($s) => $s->whereNull('effective_to')->orWhere('effective_to', '>', now())))
            ->count();
        $scheduledPriceCount = PriceVersion::query()
            ->where('state', PriceVersionState::Approved->value)
            ->where('effective_from', '>', now())
            ->whereHas('lines', fn ($l) => $l->whereIn('store_id', $scopedStoreIds))
            ->count();
        $unpricedCount = $unpricedProducts->total();

        $diffVersion = ($this->showDiffModal && $this->compareVersionId !== null)
            ? PriceVersion::query()
                ->whereHas('lines', fn ($lines) => $lines->whereIn('store_id', $visibleStoreIds))
                ->with(['priceList', 'lines' => fn ($lines) => $lines->whereIn('store_id', $visibleStoreIds)->with(['product', 'store'])])
                ->find($this->compareVersionId)
            : null;
        $diffPrevious = $diffVersion === null ? null : PriceVersion::query()
            ->whereHas('lines', fn ($lines) => $lines->whereIn('store_id', $visibleStoreIds))
            ->with(['lines' => fn ($lines) => $lines->whereIn('store_id', $visibleStoreIds)->with(['product', 'store'])])
            ->where('price_list_id', $diffVersion->price_list_id)->where('version', '<', $diffVersion->version)->latest('version')->first();

        return view('pricing.index', compact(
            'user',
            'versions',
            'products',
            'selectedProduct',
            'selectedCurrentPrice',
            'stores',
            'unpricedProducts',
            'activePriceCount',
            'scheduledPriceCount',
            'unpricedCount',
            'diffVersion',
            'diffPrevious',
        ));
    }
};
?>
@php
    $pt = static fn (string $ar, string $en): string => str_starts_with(app()->getLocale(), 'ar') ? $ar : $en;
    $pageTitle = match ($mode) {
        'unpriced' => $pt('أصناف بدون سعر', 'Unpriced products'),
        'history' => $pt('سجل تغييرات الأسعار', 'Price history'),
        default => $pt('تغيير أسعار البيع', 'Selling prices'),
    };
    $hasActiveFilters = $search !== '' || $statusFilter !== 'all' || $effectiveFrom !== '' || $effectiveTo !== '';
@endphp
<x-app.page :title="$pageTitle" :description="$pt('اختر المنتج واكتب السعر الجديد ليُطبّق فورًا في نقطة البيع.', 'Pick a product and enter a new price to apply it immediately at POS.')" :breadcrumbs="$pt('التسعير', 'Pricing')" max-width="7xl" class="pricing-screen" data-pricing-mode="{{ $mode }}">
    <x-slot:actions>
        <div class="flex flex-wrap items-center gap-2">
            @can('pricing_lists.view')
                <flux:button href="{{ route('pricing.lists') }}" variant="subtle" size="sm" icon="banknotes" wire:navigate>{{ $pt('قوائم الأسعار', 'Price lists') }}</flux:button>
            @endcan
            <flux:button href="{{ route('pricing.labels') }}" variant="subtle" size="sm" icon="printer" wire:navigate>{{ $pt('ملصقات الأسعار', 'Price labels') }}</flux:button>
            @can('pricing_labels.create')
                @can('pricing_labels.submit')
                    <flux:button variant="subtle" size="sm" wire:click="openImportForm" icon="arrow-up-tray">{{ $pt('استيراد CSV', 'Import CSV') }}</flux:button>
                @endcan
            @endcan
        </div>
    </x-slot:actions>

    <div class="space-y-5">
        @if (session('status'))
            <flux:callout variant="success" icon="check-circle">{{ session('status') }}</flux:callout>
        @endif
        @error('approval')
            <flux:callout variant="danger" icon="exclamation-triangle">{{ $message }}</flux:callout>
        @enderror

        <div class="flex flex-wrap items-center justify-between gap-3">
            <nav class="flex flex-wrap gap-2" aria-label="{{ __('Pricing views') }}">
                <flux:button size="sm" :variant="$mode !== 'unpriced' ? 'primary' : 'subtle'" href="{{ route('pricing.index') }}" wire:navigate>{{ $pt('تغيير الأسعار والسجل', 'Change prices & history') }}</flux:button>
                <flux:button size="sm" :variant="$mode === 'unpriced' ? 'primary' : 'subtle'" href="{{ route('pricing.focus', ['mode' => 'unpriced']) }}" wire:navigate>
                    {{ $pt('أصناف بدون سعر', 'Unpriced products') }}@if($unpricedCount > 0) ({{ $unpricedCount }})@endif
                </flux:button>
            </nav>

            <div class="flex flex-wrap items-center gap-2 text-xs">
                <span class="inline-flex items-center gap-1.5 rounded-full border border-emerald-200 bg-emerald-50 px-3 py-1 font-medium text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-300">
                    <span class="size-1.5 rounded-full bg-emerald-500"></span>
                    {{ $activePriceCount }} {{ $pt('سعر مفعّل', 'active prices') }}
                </span>
                @if ($scheduledPriceCount > 0)
                    <span class="inline-flex items-center gap-1.5 rounded-full border border-sky-200 bg-sky-50 px-3 py-1 font-medium text-sky-800 dark:border-sky-900 dark:bg-sky-950/40 dark:text-sky-300">
                        {{ $scheduledPriceCount }} {{ $pt('مجدول', 'scheduled') }}
                    </span>
                @endif
            </div>
        </div>

        @if ($mode !== 'unpriced')
            @can('pricing_labels.create')
                @can('pricing_labels.submit')
                    <section
                        id="quick-price-form"
                        class="rounded-2xl border border-border bg-surface p-5 shadow-xs"
                        x-data
                        x-on:pricing-focus-amount.window="$el.scrollIntoView({ behavior: 'smooth', block: 'center' }); $nextTick(() => $refs.newPriceInput?.focus())"
                        aria-labelledby="quick-price-heading"
                    >
                        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-border pb-3">
                            <div class="flex items-center gap-2.5">
                                <h2 id="quick-price-heading" class="text-base font-bold text-text-primary">{{ $pt('تغيير سعر منتج', 'Change a product price') }}</h2>
                                <span class="rounded-full bg-emerald-100 px-2.5 py-0.5 text-xs font-semibold text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300">{{ $pt('يُطبّق فورًا بدون اعتماد', 'Applies immediately') }}</span>
                            </div>
                            @if($stores->count() === 1)
                                <span class="text-xs text-text-muted">{{ $pt('منفذ البيع', 'Selling outlet') }}: <strong class="text-text-primary">{{ HumanName::name($stores->first()) }}</strong></span>
                            @endif
                        </div>

                        <form wire:submit="saveProposal" class="mt-4 space-y-4">
                            @error('proposal')
                                <flux:callout variant="danger" icon="exclamation-triangle">{{ $message }}</flux:callout>
                            @enderror

                            @if($stores->count() === 1)
                                <input type="hidden" wire:model="form.store_id" />
                            @endif

                            <div class="grid items-end gap-4 lg:grid-cols-12">
                                <div class="space-y-2 lg:col-span-6">
                                    <flux:input
                                        wire:model.live.debounce.250ms="productSearch"
                                        x-on:keydown.enter.prevent
                                        size="sm"
                                        icon="magnifying-glass"
                                        :label="$pt('1. اختر المنتج', '1. Select product')"
                                        :placeholder="$pt('ابحث باسم المنتج أو الكود لتصفية القائمة...', 'Search product name or code to filter...')"
                                    />
                                    <flux:select wire:model.live="form.product_id" aria-label="{{ $pt('المنتج', 'Product') }}">
                                        <option value="">{{ $pt('— اختر المنتج من القائمة —', '— Choose a product —') }}</option>
                                        @foreach ($products as $product)
                                            <option wire:key="pricing-product-{{ $product->id }}" value="{{ $product->id }}">{{ HumanName::text($product) }}</option>
                                        @endforeach
                                    </flux:select>
                                    <flux:error name="form.product_id" />
                                    @if ($selectedProduct)
                                        <div class="flex flex-wrap items-center gap-2 rounded-lg bg-surface-muted px-3 py-2 text-xs">
                                            <span class="text-text-muted">{{ $pt('السعر الحالي:', 'Current price:') }}</span>
                                            @if ($selectedCurrentPrice !== null && (float) $selectedCurrentPrice > 0)
                                                <strong class="text-sm text-text-primary" dir="ltr"><x-money :amount="$selectedCurrentPrice" /> {{ $pt('ج.م', 'EGP') }}</strong>
                                            @else
                                                <strong class="text-amber-700 dark:text-amber-400">{{ $pt('غير مسعّر', 'Not priced') }}</strong>
                                            @endif
                                        </div>
                                    @endif
                                </div>

                                @if($stores->count() > 1)
                                    <div class="lg:col-span-3">
                                        <flux:select wire:model.live="form.store_id" :label="$pt('منفذ البيع', 'Selling outlet')">
                                            <option value="">{{ __('Select store') }}</option>
                                            @foreach ($stores as $store)
                                                <option value="{{ $store->id }}">{{ HumanName::text($store) }}</option>
                                            @endforeach
                                        </flux:select>
                                    </div>
                                @endif

                                <div class="lg:col-span-3">
                                    <flux:input
                                        x-ref="newPriceInput"
                                        wire:model="form.amount"
                                        :label="$pt('2. السعر الجديد (ج.م)', '2. New price (EGP)')"
                                        type="number"
                                        step="0.01"
                                        min="0.01"
                                        inputmode="decimal"
                                        :placeholder="$pt('مثال: 35.00', 'e.g. 35.00')"
                                    />
                                </div>

                                <div class="{{ $stores->count() > 1 ? 'lg:col-span-12 flex justify-end' : 'lg:col-span-3' }}">
                                    <flux:button type="submit" variant="primary" icon="check" class="w-full" wire:loading.attr="disabled" wire:target="saveProposal">
                                        <span wire:loading.remove wire:target="saveProposal">{{ $pt('حفظ وتطبيق السعر فورًا', 'Save & apply price now') }}</span>
                                        <span wire:loading wire:target="saveProposal">{{ $pt('جاري الحفظ...', 'Saving...') }}</span>
                                    </flux:button>
                                </div>
                            </div>

                            <details class="rounded-xl border border-border/80 bg-surface-muted/40 px-4 py-2.5 text-sm">
                                <summary class="cursor-pointer select-none font-medium text-text-muted hover:text-text-primary">
                                    {{ $pt('خيارات إضافية (اختياري: موعد بدء/انتهاء، سبب التغيير، أو سعر مفتوح)', 'Optional settings (start/end date, change note, or open price)') }}
                                </summary>
                                <div class="mt-4 grid gap-4 border-t border-border/70 pt-4 sm:grid-cols-2 lg:grid-cols-3">
                                    <flux:input wire:model="form.effective_from" :label="$pt('يبدأ من تاريخ (اتركه فارغًا للتطبيق فورًا)', 'Starts at (leave blank for immediate)')" type="datetime-local" />
                                    <flux:input wire:model="form.effective_to" :label="$pt('ينتهي في تاريخ (اختياري)', 'Ends at (optional)')" type="datetime-local" />
                                    <flux:input wire:model="form.reason_text" :label="$pt('سبب التغيير / ملاحظة (اختياري)', 'Reason / note (optional)')" />
                                </div>
                                <div class="mt-3 space-y-3">
                                    <flux:checkbox wire:model.live="form.open_price_allowed" :label="$pt('السماح بسعر مفتوح عند الكاشير بحدود مسموحة', 'Allow open price at POS within limits')" />
                                    @if ($form['open_price_allowed'])
                                        <div class="grid gap-3 sm:grid-cols-3">
                                            <flux:input wire:model="form.reference_amount" :label="$pt('السعر المرجعي', 'Reference price')" type="number" step="0.01" />
                                            <flux:input wire:model="form.open_price_minimum" :label="$pt('الحد الأدنى المسموح', 'Minimum price')" type="number" step="0.01" />
                                            <flux:input wire:model="form.open_price_maximum" :label="$pt('الحد الأقصى المسموح', 'Maximum price')" type="number" step="0.01" />
                                        </div>
                                    @endif
                                </div>
                            </details>
                        </form>
                    </section>
                @endcan
            @endcan
        @endif

        @if ($mode === 'unpriced')
            <flux:card>
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <flux:heading size="lg">{{ $pt('أصناف بدون سعر بيع', 'Unpriced products') }}</flux:heading>
                        <flux:text class="mt-1">{{ $pt('هذه المنتجات النشطة ليس لها سعر بيع أساسي بعد. اضغط على أي منتج لتسعيره فورًا.', 'These active products do not have a base selling price yet. Click one to price it now.') }}</flux:text>
                    </div>
                    <flux:input wire:model.live.debounce.300ms="search" size="sm" icon="magnifying-glass" :placeholder="$pt('ابحث باسم المنتج أو الكود...', 'Search product or code...')" class="w-full sm:w-64" />
                </div>
                <div class="mt-4 grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                    @forelse ($unpricedProducts as $unpricedProduct)
                        <div class="flex items-center justify-between gap-3 rounded-xl border border-amber-200 bg-amber-50 px-3 py-2.5 text-sm dark:border-amber-900 dark:bg-amber-950/30">
                            <div class="min-w-0">
                                <div class="truncate font-semibold">{{ HumanName::name($unpricedProduct) }}</div>
                                @if(filled($unpricedProduct->item_code))
                                    <div class="text-xs text-zinc-600 dark:text-zinc-300" dir="ltr">{{ $unpricedProduct->item_code }}</div>
                                @endif
                            </div>
                            @can('pricing_labels.create')
                                @can('pricing_labels.submit')
                                    <flux:button size="xs" variant="primary" wire:click="selectProductForEdit({{ $unpricedProduct->id }})">{{ $pt('تسعير', 'Set price') }}</flux:button>
                                @endcan
                            @endcan
                        </div>
                    @empty
                        <x-state.empty :title="$pt('كل المنتجات مسعّرة بالفعل.', 'All active products already have a selling price.')" />
                    @endforelse
                </div>
                @if($unpricedProducts->hasPages())<div class="mt-4">{{ $unpricedProducts->links() }}</div>@endif
            </flux:card>
        @else
            <x-tables.data-panel :title="$pt('سجل تغييرات الأسعار', 'Price change history')">
                <div class="space-y-3 border-b border-border px-4 py-3 sm:px-5">
                    <div class="flex flex-wrap items-end gap-3">
                        <div class="min-w-60 flex-1">
                            <flux:input wire:model.live.debounce.300ms="search" size="sm" icon="magnifying-glass" :placeholder="$pt('ابحث باسم المنتج أو الكود في سجل الأسعار...', 'Search product name or code in history...')" />
                        </div>
                        @if($stores->count() > 1)
                            <div class="w-56">
                                <flux:select wire:model.live="storeFilter" size="sm" aria-label="{{ $pt('منفذ البيع', 'Store') }}">
                                    <option value="all">{{ $pt('كل منافذ البيع', 'All stores') }}</option>
                                    @foreach($stores as $store)
                                        <option value="{{ $store->id }}">{{ HumanName::text($store) }}</option>
                                    @endforeach
                                </flux:select>
                            </div>
                        @endif
                        @if($hasActiveFilters)
                            <flux:button size="sm" wire:click="resetFilters" variant="ghost" icon="arrow-path">{{ $pt('مسح البحث', 'Clear') }}</flux:button>
                        @endif
                    </div>

                    <details class="text-xs text-text-muted">
                        <summary class="cursor-pointer select-none hover:text-text-primary">{{ $pt('تصفية حسب التاريخ أو الحالة', 'Filter by date or status') }}</summary>
                        <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                            <flux:select wire:model.live="statusFilter" size="sm" :label="$pt('الحالة', 'Status')">
                                <option value="all">{{ $pt('الكل', 'All') }}</option>
                                <option value="approved">{{ $pt('مفعّل / مجدول', 'Active / scheduled') }}</option>
                                <option value="superseded">{{ $pt('سعر سابق', 'Previous') }}</option>
                                <option value="draft">{{ $pt('مسودة قديمة', 'Legacy draft') }}</option>
                            </flux:select>
                            <flux:input wire:model.live="effectiveFrom" size="sm" type="date" :label="$pt('من تاريخ', 'From date')" />
                            <flux:input wire:model.live="effectiveTo" size="sm" type="date" :label="$pt('إلى تاريخ', 'To date')" />
                            <flux:select wire:model.live="perPage" size="sm" :label="$pt('عدد السطور', 'Rows')">
                                <option value="12">12</option>
                                <option value="24">24</option>
                                <option value="48">48</option>
                            </flux:select>
                        </div>
                    </details>
                </div>

                <table class="data-table responsive-resource-table min-w-full text-start text-sm">
                    <thead>
                        <tr>
                            <th scope="col"><button type="button" wire:click="sortBy('id')" class="font-semibold">{{ $pt('المنتج', 'Product') }}</button></th>
                            <th scope="col">{{ $pt('السعر', 'Price') }}</th>
                            <th scope="col"><button type="button" wire:click="sortBy('effective_from')" class="font-semibold">{{ $pt('السريان', 'Validity') }}</button></th>
                            <th scope="col">{{ $pt('الحالة', 'Status') }}</th>
                            <th scope="col">{{ $pt('إجراء', 'Action') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($versions as $version)
                            @php
                                $line = $version->lines->first();
                                $isScheduled = $version->state === PriceVersionState::Approved && $version->effective_from !== null && $version->effective_from->isFuture();
                                $isExpired = $version->state === PriceVersionState::Approved && $version->effective_to !== null && $version->effective_to->lte(now());
                                $statusColor = match (true) {
                                    $isScheduled => 'sky',
                                    $isExpired || $version->state === PriceVersionState::Superseded || $version->state === PriceVersionState::Cancelled => 'zinc',
                                    $version->state === PriceVersionState::Approved => 'emerald',
                                    $version->state === PriceVersionState::Rejected => 'rose',
                                    default => 'amber',
                                };
                                $statusText = match (true) {
                                    $isScheduled => $pt('مجدول', 'Scheduled'),
                                    $isExpired => $pt('منتهي', 'Expired'),
                                    $version->state === PriceVersionState::Approved => $pt('مفعّل', 'Active'),
                                    $version->state === PriceVersionState::Superseded => $pt('سعر سابق', 'Previous'),
                                    $version->state === PriceVersionState::Draft || $version->state === PriceVersionState::Submitted => $pt('غير مفعّل', 'Not active'),
                                    $version->state === PriceVersionState::Rejected => $pt('ملغى', 'Cancelled'),
                                    default => $pt('ملغى', 'Cancelled'),
                                };
                            @endphp
                            <tr wire:key="price-version-{{ $version->id }}" class="align-middle">
                                <td data-primary>
                                    <div class="font-semibold text-text-primary">{{ HumanName::name($line?->product) }}</div>
                                    <div class="mt-0.5 flex flex-wrap items-center gap-2 text-xs text-text-muted">
                                        @if(filled($line?->product?->item_code))
                                            <span dir="ltr">{{ $line->product->item_code }}</span>
                                        @endif
                                        @if($stores->count() > 1 && $line?->store)
                                            <span>· {{ HumanName::name($line->store) }}</span>
                                        @endif
                                    </div>
                                </td>
                                <td data-label="{{ $pt('السعر', 'Price') }}" class="font-bold text-text-primary">
                                    <span dir="ltr"><x-money :amount="$line?->amount" /></span> {{ $pt('ج.م', 'EGP') }}
                                </td>
                                <td data-label="{{ $pt('السريان', 'Validity') }}" class="text-xs text-text-muted">
                                    @if ($isScheduled)
                                        <div>{{ $pt('يبدأ في', 'Starts') }} <span dir="ltr">{{ $version->effective_from?->format('Y-m-d H:i') }}</span></div>
                                    @elseif ($version->state === PriceVersionState::Superseded)
                                        <div>{{ $pt('تم استبداله بسعر أحدث', 'Replaced by newer price') }}</div>
                                    @else
                                        <div>{{ $pt('ساري الآن', 'Active now') }}</div>
                                    @endif
                                    @if ($version->effective_to)
                                        <div class="mt-0.5">{{ $pt('حتى', 'Until') }} <span dir="ltr">{{ $version->effective_to->format('Y-m-d H:i') }}</span></div>
                                    @endif
                                    @if (filled($version->reason_text))
                                        <div class="mt-0.5 truncate max-w-xs">{{ $version->reason_text }}</div>
                                    @endif
                                </td>
                                <td data-label="{{ $pt('الحالة', 'Status') }}">
                                    <flux:badge :color="$statusColor" size="sm">{{ $statusText }}</flux:badge>
                                </td>
                                <td data-label="{{ $pt('إجراء', 'Action') }}">
                                    <div class="flex flex-wrap items-center gap-2">
                                        @can('pricing_labels.create')
                                            @can('pricing_labels.submit')
                                                @if ($line?->product_id)
                                                    <flux:button size="xs" variant="subtle" icon="pencil-square" wire:click="selectProductForEdit({{ $line->product_id }}, {{ $line->store_id ?? 'null' }})">{{ $pt('تعديل السعر', 'Edit price') }}</flux:button>
                                                @endif
                                            @endcan
                                        @endcan
                                        <flux:button size="xs" variant="ghost" wire:click="openDiff({{ $version->id }})">{{ $pt('مقارنة', 'Compare') }}</flux:button>
                                        @can('pricing_labels.submit')
                                            @if ($version->state === PriceVersionState::Draft)
                                                <flux:button size="xs" variant="primary" wire:click="submitProposal({{ $version->id }})">{{ $pt('تطبيق الآن', 'Apply now') }}</flux:button>
                                            @elseif ($version->state === PriceVersionState::Submitted)
                                                <flux:button size="xs" variant="primary" wire:click="approveProposal({{ $version->id }})">{{ $pt('تطبيق الآن', 'Apply now') }}</flux:button>
                                            @endif
                                        @endcan
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5">
                                    <x-state.empty :title="$pt('لا توجد تغييرات أسعار مسجلة بعد.', 'No price changes recorded yet.')" :description="$pt('اختر منتجًا واكتب السعر الجديد بالأعلى ليظهر هنا فورًا.', 'Pick a product and enter a new price above to apply it immediately.')" />
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
                <x-slot:footer>{{ $versions->links() }}</x-slot:footer>
            </x-tables.data-panel>
        @endif

        @if ($showImportForm)
            <flux:modal wire:model="showImportForm" name="price-import" class="md:w-[48rem]">
                <div class="space-y-4">
                    <flux:heading size="lg">{{ $pt('استيراد أسعار من CSV', 'Import prices from CSV') }}</flux:heading>
                    <flux:text>{{ $pt('الأعمدة: item_code, store_code, amount, effective_from, source_reference. الأسعار المستوردة تُطبّق فورًا.', 'Columns: item_code, store_code, amount, effective_from, source_reference. Imported prices apply immediately.') }}</flux:text>
                    <flux:textarea wire:model="importCsv" :label="$pt('بيانات CSV', 'CSV rows')" rows="10" />
                    <div class="flex justify-end gap-2">
                        <flux:button wire:click="$set('showImportForm', false)">{{ __('Cancel') }}</flux:button>
                        <flux:button variant="primary" wire:click="importProposals">{{ $pt('استيراد وتطبيق فورًا', 'Import & apply now') }}</flux:button>
                    </div>
                </div>
            </flux:modal>
        @endif

        @if ($showDiffModal && $diffVersion)
            <flux:modal wire:model="showDiffModal" name="price-diff" class="md:w-[44rem]">
                <div class="space-y-4">
                    <div class="flex items-start justify-between gap-4">
                        <div>
                            <flux:heading size="lg">{{ $pt('مقارنة تغيير السعر', 'Price change comparison') }}</flux:heading>
                            <flux:text>{{ HumanName::name($diffVersion->lines->first()?->product) }} · v{{ $diffVersion->version }}</flux:text>
                        </div>
                        <flux:button size="sm" wire:click="closeDiff">{{ __('Close') }}</flux:button>
                    </div>
                    @php($newLine = $diffVersion->lines->first())
                    @php($oldLine = $diffPrevious?->lines->first())
                    @if ($diffPrevious)
                        <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-700">
                            <table class="min-w-full text-sm">
                                <thead class="bg-zinc-50 text-start dark:bg-zinc-800/60">
                                    <tr>
                                        <th class="px-3 py-2">{{ __('Field') }}</th>
                                        <th class="px-3 py-2">{{ $pt('السعر السابق', 'Previous') }} (v{{ $diffPrevious->version }})</th>
                                        <th class="px-3 py-2">{{ $pt('السعر الحالي', 'Current') }} (v{{ $diffVersion->version }})</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                                    <tr>
                                        <td class="px-3 py-2">{{ $pt('السعر', 'Price') }}</td>
                                        <td class="px-3 py-2" dir="ltr">{{ $oldLine?->amount ?: '—' }}</td>
                                        <td class="px-3 py-2 font-semibold" dir="ltr">{{ $newLine?->amount ?: '—' }}</td>
                                    </tr>
                                    <tr>
                                        <td class="px-3 py-2">{{ $pt('يبدأ من', 'Effective from') }}</td>
                                        <td class="px-3 py-2" dir="ltr">{{ optional($diffPrevious->effective_from)->format('Y-m-d H:i') ?: $pt('فوري', 'Immediate') }}</td>
                                        <td class="px-3 py-2" dir="ltr">{{ optional($diffVersion->effective_from)->format('Y-m-d H:i') ?: $pt('فوري', 'Immediate') }}</td>
                                    </tr>
                                    <tr>
                                        <td class="px-3 py-2">{{ $pt('السبب / الملاحظة', 'Reason / note') }}</td>
                                        <td class="px-3 py-2">{{ $diffPrevious->reason_text ?: '—' }}</td>
                                        <td class="px-3 py-2">{{ $diffVersion->reason_text ?: '—' }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    @else
                        <flux:callout>{{ $pt('هذا أول سعر مسجل في هذه القائمة؛ لا يوجد سعر سابق للمقارنة.', 'This is the first recorded version; no previous price exists.') }}</flux:callout>
                    @endif
                </div>
            </flux:modal>
        @endif
    </div>
</x-app.page>
