<?php

use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductUnit;
use App\Modules\Customer\Models\Customer;
use App\Modules\Customer\Models\CustomerGroup;
use App\Modules\Platform\Models\Company;
use App\Modules\Pricing\Actions\AssignCustomerGroupPriceListAction;
use App\Modules\Pricing\Actions\AssignCustomerPriceListAction;
use App\Modules\Pricing\Actions\SavePriceListAction;
use App\Modules\Pricing\Actions\SaveProductPriceOverrideAction;
use App\Modules\Pricing\Models\PriceList;
use App\Modules\Pricing\Models\ProductPriceOverride;
use App\Modules\Pricing\Services\PriceListResolver;
use App\Support\HumanName;
use App\Support\RequestMemo;
use App\Support\UserSafeError;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Price lists')] class extends Component
{
    use WithPagination;

    public string $search = '';

    public string $statusFilter = 'all';

    public bool $showForm = false;

    public ?int $editingId = null;

    public string $pricingMode = 'discount';

    public string $percentMagnitude = '5';

    public array $form = [
        'name_ar' => '',
        'name_en' => '',
        'status' => 'active',
        'effective_from' => '',
        'effective_to' => '',
        'notes' => '',
    ];

    public bool $showCustomersModal = false;

    public bool $showGroupsModal = false;

    public ?int $activeListId = null;

    public string $customerSearch = '';

    public string $groupSearch = '';

    public bool $showOverridesModal = false;

    public string $overrideProductSearch = '';

    public string $overrideProductId = '';

    public string $overrideUnitId = '';

    public string $overrideAmount = '';

    public string $overrideNote = '';

    public function mount(): void
    {
        Gate::authorize('pricing_lists.view');
    }

    public function updatingSearch(string $value): void
    {
        $this->search = Str::limit($value, 100, '');
        $this->resetPage();
    }

    public function updatingStatusFilter(): void
    {
        $this->resetPage();
    }

    public function openCreate(): void
    {
        Gate::authorize('pricing_lists.manage');
        $this->resetValidation();
        $this->resetErrorBag('listForm');
        $this->editingId = null;
        $this->pricingMode = 'discount';
        $this->percentMagnitude = '5';
        $this->form = [
            'name_ar' => '',
            'name_en' => '',
            'status' => 'active',
            'effective_from' => '',
            'effective_to' => '',
            'notes' => '',
        ];
        $this->showForm = true;
    }

    public function applyPreset(string $nameAr, string $nameEn, string $mode, string $percent): void
    {
        Gate::authorize('pricing_lists.manage');
        $this->form['name_ar'] = $nameAr;
        $this->form['name_en'] = $nameEn;
        $this->pricingMode = in_array($mode, ['discount', 'markup', 'custom'], true) ? $mode : 'discount';
        $this->percentMagnitude = $percent;
        $this->resetValidation();
        $this->resetErrorBag('listForm');
    }

    public function openEdit(int $id): void
    {
        Gate::authorize('pricing_lists.manage');
        $this->resetValidation();
        $this->resetErrorBag('listForm');
        $list = $this->companyPriceList($id);
        abort_if($list->isBase(), 422);

        $pct = (float) $list->percentage_increase;
        if ($pct < 0) {
            $this->pricingMode = 'discount';
            $this->percentMagnitude = rtrim(rtrim(number_format(abs($pct), 4, '.', ''), '0'), '.');
        } elseif ($pct > 0) {
            $this->pricingMode = 'markup';
            $this->percentMagnitude = rtrim(rtrim(number_format($pct, 4, '.', ''), '0'), '.');
        } else {
            $this->pricingMode = 'custom';
            $this->percentMagnitude = '0';
        }

        $this->editingId = $id;
        $this->form = [
            'name_ar' => $list->name_ar,
            'name_en' => $list->name_en,
            'status' => $list->status,
            'effective_from' => $list->effective_from?->toDateString() ?? '',
            'effective_to' => $list->effective_to?->toDateString() ?? '',
            'notes' => $list->notes ?? '',
        ];
        $this->showForm = true;
    }

    public function save(SavePriceListAction $action): void
    {
        Gate::authorize('pricing_lists.manage');
        $this->resetErrorBag('listForm');
        $isArabic = str_starts_with(app()->getLocale(), 'ar');

        $rules = [
            'pricingMode' => ['required', Rule::in(['discount', 'markup', 'custom'])],
            'form.name_ar' => ['required', 'string', 'max:255'],
            'form.name_en' => ['nullable', 'string', 'max:255'],
            'form.status' => ['required', Rule::in(['active', 'inactive'])],
            'form.effective_from' => ['nullable', 'date'],
            'form.effective_to' => array_values(array_filter([
                'nullable',
                'date',
                filled($this->form['effective_from'] ?? null) ? 'after_or_equal:form.effective_from' : null,
            ])),
            'form.notes' => ['nullable', 'string', 'max:2000'],
        ];
        if ($this->pricingMode === 'discount') {
            $rules['percentMagnitude'] = ['required', 'numeric', 'gt:0', 'lt:100', 'decimal:0,4'];
        } elseif ($this->pricingMode === 'markup') {
            $rules['percentMagnitude'] = ['required', 'numeric', 'gt:0', 'max:9999', 'decimal:0,4'];
        }

        $attributes = [
            'form.name_ar' => $isArabic ? 'اسم القائمة' : 'list name',
            'form.name_en' => $isArabic ? 'الاسم بالإنجليزية' : 'English name',
            'percentMagnitude' => $isArabic ? 'النسبة المئوية' : 'percentage',
            'form.effective_from' => $isArabic ? 'تاريخ البداية' : 'effective from',
            'form.effective_to' => $isArabic ? 'تاريخ الانتهاء' : 'effective to',
        ];

        $data = $this->validate($rules, [], $attributes);
        $magnitude = trim((string) $this->percentMagnitude);
        $signedPercentage = match ($this->pricingMode) {
            'discount' => '-'.$magnitude,
            'markup' => $magnitude,
            default => '0',
        };

        $nameAr = trim((string) $data['form']['name_ar']);
        $nameEn = trim((string) ($data['form']['name_en'] ?? ''));

        $payload = [
            'name_ar' => $nameAr,
            'name_en' => $nameEn !== '' ? $nameEn : $nameAr,
            'percentage_increase' => $signedPercentage,
            'status' => $data['form']['status'],
            'effective_from' => $data['form']['effective_from'] ?? '',
            'effective_to' => $data['form']['effective_to'] ?? '',
            'notes' => $data['form']['notes'] ?? '',
        ];

        try {
            $editing = $this->editingId ? $this->companyPriceList($this->editingId) : null;
            $action->execute($payload, $editing);
            RequestMemo::forget('pricing.');
        } catch (AuthorizationException) {
            $this->addError('listForm', __('Unable to complete the request. Please review the data and try again.'));

            return;
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $messages) {
                foreach ($messages as $message) {
                    $this->addError('listForm', (string) $message);
                }
            }

            return;
        } catch (Throwable $exception) {
            $this->addError('listForm', UserSafeError::message($exception));

            return;
        }

        $this->showForm = false;
        $message = $isArabic ? 'تم حفظ قائمة الأسعار بنجاح.' : 'Price list saved successfully.';
        session()->flash('status', $message);
        Flux::toast(variant: 'success', text: $message);
    }

    public function openCustomers(int $listId): void
    {
        Gate::authorize('pricing_lists.assign');
        $list = $this->companyPriceList($listId);
        abort_if($list->isBase(), 422);

        $this->resetErrorBag('customerAssign');
        $this->activeListId = $list->id;
        $this->customerSearch = '';
        $this->showCustomersModal = true;
    }

    public function updatedShowCustomersModal(bool $value): void
    {
        if (! $value) {
            $this->activeListId = null;
            $this->customerSearch = '';
        }
    }

    public function assignCustomer(int $customerId, AssignCustomerPriceListAction $action): void
    {
        Gate::authorize('pricing_lists.assign');
        $this->resetErrorBag('customerAssign');
        if ($this->activeListId === null) {
            return;
        }

        $companyId = $this->activeCompanyId();
        $list = $this->companyPriceList($this->activeListId);
        $customer = Customer::query()
            ->where('status', 'active')
            ->whereNull('merged_into_id')
            ->whereHas('createdStore', fn ($q) => $q->where('company_id', $companyId))
            ->findOrFail($customerId);

        try {
            $action->execute($this->actor(), $customer, $list);
            RequestMemo::forget('pricing.');
        } catch (AuthorizationException) {
            $this->addError('customerAssign', __('Unable to complete the request. Please review the data and try again.'));

            return;
        } catch (InvalidArgumentException $exception) {
            $this->addError('customerAssign', $exception->getMessage());

            return;
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $messages) {
                foreach ($messages as $message) {
                    $this->addError('customerAssign', (string) $message);
                }
            }

            return;
        } catch (Throwable $exception) {
            $this->addError('customerAssign', UserSafeError::message($exception));

            return;
        }

        Flux::toast(variant: 'success', text: str_starts_with(app()->getLocale(), 'ar')
            ? 'تم ربط العميل بقائمة الأسعار.'
            : 'Customer assigned to price list.');
    }

    public function removeCustomer(int $customerId, AssignCustomerPriceListAction $action): void
    {
        Gate::authorize('pricing_lists.assign');
        $this->resetErrorBag('customerAssign');
        if ($this->activeListId === null) {
            return;
        }

        $companyId = $this->activeCompanyId();
        $customer = Customer::query()
            ->where('price_list_id', $this->activeListId)
            ->whereNull('merged_into_id')
            ->whereHas('createdStore', fn ($q) => $q->where('company_id', $companyId))
            ->findOrFail($customerId);

        try {
            $action->execute($this->actor(), $customer, null);
            RequestMemo::forget('pricing.');
        } catch (AuthorizationException) {
            $this->addError('customerAssign', __('Unable to complete the request. Please review the data and try again.'));

            return;
        } catch (InvalidArgumentException $exception) {
            $this->addError('customerAssign', $exception->getMessage());

            return;
        } catch (Throwable $exception) {
            $this->addError('customerAssign', UserSafeError::message($exception));

            return;
        }

        Flux::toast(variant: 'success', text: str_starts_with(app()->getLocale(), 'ar')
            ? 'تمت إزالة العميل وعاد للسعر القطاعي الافتراضي.'
            : 'Customer returned to default retail pricing.');
    }

    public function openGroups(int $listId): void
    {
        Gate::authorize('pricing_lists.assign');
        $list = $this->companyPriceList($listId);
        abort_if($list->isBase(), 422);

        $this->resetErrorBag('groupAssign');
        $this->activeListId = $list->id;
        $this->groupSearch = '';
        $this->showGroupsModal = true;
    }

    public function updatedShowGroupsModal(bool $value): void
    {
        if (! $value) {
            $this->activeListId = null;
            $this->groupSearch = '';
        }
    }

    public function assignGroup(int $groupId, AssignCustomerGroupPriceListAction $action): void
    {
        Gate::authorize('pricing_lists.assign');
        $this->resetErrorBag('groupAssign');
        if ($this->activeListId === null) {
            return;
        }

        $companyId = $this->activeCompanyId();
        $list = $this->companyPriceList($this->activeListId);
        $group = CustomerGroup::query()
            ->forCompany($companyId)
            ->active()
            ->findOrFail($groupId);

        try {
            $action->execute($this->actor(), $group, $list);
            RequestMemo::forget('pricing.');
        } catch (AuthorizationException) {
            $this->addError('groupAssign', __('Unable to complete the request. Please review the data and try again.'));

            return;
        } catch (InvalidArgumentException $exception) {
            $this->addError('groupAssign', $exception->getMessage());

            return;
        } catch (Throwable $exception) {
            $this->addError('groupAssign', UserSafeError::message($exception));

            return;
        }

        Flux::toast(variant: 'success', text: str_starts_with(app()->getLocale(), 'ar')
            ? 'تم ربط مجموعة العملاء بقائمة الأسعار.'
            : 'Customer group assigned to price list.');
    }

    public function removeGroup(int $groupId, AssignCustomerGroupPriceListAction $action): void
    {
        Gate::authorize('pricing_lists.assign');
        $this->resetErrorBag('groupAssign');
        if ($this->activeListId === null) {
            return;
        }

        $companyId = $this->activeCompanyId();
        $group = CustomerGroup::query()
            ->forCompany($companyId)
            ->where('price_list_id', $this->activeListId)
            ->findOrFail($groupId);

        try {
            $action->execute($this->actor(), $group, null);
            RequestMemo::forget('pricing.');
        } catch (AuthorizationException) {
            $this->addError('groupAssign', __('Unable to complete the request. Please review the data and try again.'));

            return;
        } catch (InvalidArgumentException $exception) {
            $this->addError('groupAssign', $exception->getMessage());

            return;
        } catch (Throwable $exception) {
            $this->addError('groupAssign', UserSafeError::message($exception));

            return;
        }

        Flux::toast(variant: 'success', text: str_starts_with(app()->getLocale(), 'ar')
            ? 'تم فك ربط المجموعة وعاد عملاؤها للسعر الافتراضي.'
            : 'Group unlinked; customers reverted to default pricing.');
    }

    public function openOverrides(int $listId): void
    {
        Gate::authorize('pricing_lists.overrides');
        $list = $this->companyPriceList($listId);
        abort_if($list->isBase(), 422);

        $this->resetValidation();
        $this->resetErrorBag('overrideForm');
        $this->activeListId = $list->id;
        $this->overrideProductSearch = '';
        $this->overrideProductId = '';
        $this->overrideUnitId = '';
        $this->overrideAmount = '';
        $this->overrideNote = '';
        $this->showOverridesModal = true;
    }

    public function updatedShowOverridesModal(bool $value): void
    {
        if (! $value) {
            $this->activeListId = null;
        }
    }

    public function updatedOverrideProductId(string $value): void
    {
        $this->resetErrorBag('overrideForm');
        $this->overrideUnitId = '';
        $this->overrideAmount = '';

        $productId = (int) $value;
        if ($productId <= 0) {
            return;
        }

        $units = ProductUnit::query()
            ->where('product_id', $productId)
            ->where('is_sale_unit', true)
            ->orderByDesc('is_base_unit')
            ->orderBy('id')
            ->get(['id', 'is_base_unit']);

        $defaultUnit = $units->firstWhere('is_base_unit', true) ?? $units->first();
        if ($defaultUnit !== null) {
            $this->overrideUnitId = (string) $defaultUnit->id;
            $this->prefillExistingOverride($productId, (int) $defaultUnit->id);
        }
    }

    public function updatedOverrideUnitId(string $value): void
    {
        $productId = (int) $this->overrideProductId;
        $unitId = (int) $value;
        $this->overrideAmount = '';
        if ($productId > 0 && $unitId > 0) {
            $this->prefillExistingOverride($productId, $unitId);
        }
    }

    public function saveOverride(SaveProductPriceOverrideAction $action): void
    {
        Gate::authorize('pricing_lists.overrides');
        $this->resetErrorBag('overrideForm');
        if ($this->activeListId === null) {
            return;
        }

        $isArabic = str_starts_with(app()->getLocale(), 'ar');
        $data = $this->validate([
            'overrideProductId' => ['required', 'integer', 'exists:products,id'],
            'overrideUnitId' => ['required', 'integer', 'exists:product_units,id'],
            'overrideAmount' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'overrideNote' => ['nullable', 'string', 'max:500'],
        ], [], [
            'overrideProductId' => $isArabic ? 'المنتج' : 'product',
            'overrideUnitId' => $isArabic ? 'وحدة البيع' : 'selling unit',
            'overrideAmount' => $isArabic ? 'السعر المخصص' : 'custom price',
            'overrideNote' => $isArabic ? 'ملاحظة' : 'note',
        ]);

        $product = Product::query()->sellable()->find((int) $data['overrideProductId']);
        if ($product === null) {
            $this->addError('overrideProductId', $isArabic ? 'المنتج المختار غير متاح للتسعير.' : 'The selected product cannot be priced.');

            return;
        }

        $list = $this->companyPriceList($this->activeListId);
        $note = trim((string) ($data['overrideNote'] ?? ''));
        $reason = $note !== '' ? $note : 'تخصيص سعر من قائمة الأسعار';

        try {
            $action->execute(
                product: $product,
                list: $list,
                amount: (string) $data['overrideAmount'],
                reason: $reason,
                effectiveFrom: null,
                effectiveTo: null,
                productUnitId: (int) $data['overrideUnitId'],
                minimumPrice: null,
            );
            RequestMemo::forget('pricing.');
        } catch (AuthorizationException) {
            $this->addError('overrideForm', __('Unable to complete the request. Please review the data and try again.'));

            return;
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $messages) {
                foreach ($messages as $message) {
                    $this->addError('overrideForm', (string) $message);
                }
            }

            return;
        } catch (Throwable $exception) {
            $this->addError('overrideForm', UserSafeError::message($exception));

            return;
        }

        $this->overrideProductId = '';
        $this->overrideUnitId = '';
        $this->overrideAmount = '';
        $this->overrideNote = '';
        Flux::toast(variant: 'success', text: $isArabic ? 'تم حفظ السعر المخصص بنجاح.' : 'Custom price saved.');
    }

    public function removeOverride(int $overrideId, SaveProductPriceOverrideAction $action): void
    {
        Gate::authorize('pricing_lists.overrides');
        $this->resetErrorBag('overrideForm');
        if ($this->activeListId === null) {
            return;
        }

        $companyId = $this->activeCompanyId();
        $override = ProductPriceOverride::query()
            ->where('company_id', $companyId)
            ->where('price_list_id', $this->activeListId)
            ->with(['product', 'priceList'])
            ->findOrFail($overrideId);

        try {
            $action->execute(
                product: $override->product,
                list: $override->priceList,
                amount: null,
                reason: 'إزالة السعر المخصص من قائمة الأسعار',
                effectiveFrom: null,
                effectiveTo: null,
                productUnitId: $override->product_unit_id,
                minimumPrice: null,
            );
            RequestMemo::forget('pricing.');
        } catch (AuthorizationException) {
            $this->addError('overrideForm', __('Unable to complete the request. Please review the data and try again.'));

            return;
        } catch (Throwable $exception) {
            $this->addError('overrideForm', UserSafeError::message($exception));

            return;
        }

        Flux::toast(variant: 'success', text: str_starts_with(app()->getLocale(), 'ar')
            ? 'تمت إزالة السعر المخصص.'
            : 'Custom price removed.');
    }

    private function prefillExistingOverride(int $productId, int $unitId): void
    {
        if ($this->activeListId === null) {
            return;
        }
        $existing = ProductPriceOverride::query()
            ->where('company_id', $this->activeCompanyId())
            ->where('price_list_id', $this->activeListId)
            ->where('product_id', $productId)
            ->where('product_unit_id', $unitId)
            ->first();
        if ($existing !== null) {
            $this->overrideAmount = rtrim(rtrim((string) $existing->amount, '0'), '.');
        }
    }

    private function actor(): User
    {
        $actor = request()->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    private function activeCompanyId(): int
    {
        return (int) Company::query()->where('status', 'active')->value('id');
    }

    private function companyPriceList(int $id): PriceList
    {
        return PriceList::query()
            ->where('company_id', $this->activeCompanyId())
            ->findOrFail($id);
    }

    public function with(): array
    {
        $companyId = $this->activeCompanyId();
        $isArabic = str_starts_with(app()->getLocale(), 'ar');

        $query = PriceList::query()
            ->where('company_id', $companyId)
            ->with(['customerGroups' => fn ($q) => $q->where('status', 'active')->orderBy($isArabic ? 'name_ar' : 'name_en')->select(['id', 'price_list_id', 'name_ar', 'name_en'])])
            ->withCount([
                'overrides',
                'customerGroups' => fn ($q) => $q->where('status', 'active'),
                'customers' => fn ($q) => $q->where('status', 'active')->whereNull('merged_into_id'),
            ])
            ->when($this->search !== '', function ($q): void {
                $term = '%'.$this->search.'%';
                $q->where(fn ($s) => $s->where('code', 'like', $term)->orWhere('name_ar', 'like', $term)->orWhere('name_en', 'like', $term));
            })
            ->when($this->statusFilter !== 'all', fn ($q) => $q->where('status', $this->statusFilter))
            ->orderBy('list_number');

        $previewPrice = null;
        if ($this->showForm) {
            if ($this->pricingMode === 'custom') {
                $previewPrice = '1000.000';
            } elseif (is_numeric($this->percentMagnitude) && (float) $this->percentMagnitude > 0) {
                $pct = $this->pricingMode === 'discount' ? '-'.trim($this->percentMagnitude) : trim($this->percentMagnitude);
                try {
                    $previewPrice = app(PriceListResolver::class)->calculate('1000', $pct)['rounded'];
                } catch (Throwable) {
                    $previewPrice = null;
                }
            }
        }

        $activeList = null;
        $assignedCustomers = collect();
        $availableCustomers = collect();
        $assignedGroups = collect();
        $availableGroups = collect();
        $existingOverrides = collect();
        $overrideProducts = collect();
        $overrideUnits = collect();
        $calculatedUnitPrice = null;

        if (($this->showCustomersModal || $this->showGroupsModal || $this->showOverridesModal) && $this->activeListId !== null) {
            $activeList = PriceList::query()->where('company_id', $companyId)->find($this->activeListId);
        }

        if ($this->showGroupsModal && $activeList !== null) {
            $assignedGroups = CustomerGroup::query()
                ->forCompany($companyId)
                ->active()
                ->where('price_list_id', $activeList->id)
                ->withCount(['customers as active_customers_count' => fn ($q) => $q->where('status', 'active')->whereNull('merged_into_id')])
                ->orderBy($isArabic ? 'name_ar' : 'name_en')
                ->limit(100)
                ->get(['id', 'code', 'name_ar', 'name_en', 'price_list_id']);

            $availableGroupsQuery = CustomerGroup::query()
                ->forCompany($companyId)
                ->active()
                ->where(fn ($q) => $q->whereNull('price_list_id')->orWhere('price_list_id', '!=', $activeList->id));

            if ($this->groupSearch !== '') {
                $term = '%'.trim($this->groupSearch).'%';
                $availableGroupsQuery->where(fn ($q) => $q
                    ->where('name_ar', 'like', $term)
                    ->orWhere('name_en', 'like', $term)
                    ->orWhere('code', 'like', $term));
            }

            $availableGroups = $availableGroupsQuery
                ->with('priceList:id,name_ar,name_en')
                ->withCount(['customers as active_customers_count' => fn ($q) => $q->where('status', 'active')->whereNull('merged_into_id')])
                ->orderBy($isArabic ? 'name_ar' : 'name_en')
                ->limit(50)
                ->get(['id', 'code', 'name_ar', 'name_en', 'price_list_id']);
        }

        if ($this->showCustomersModal && $activeList !== null) {
            $assignedCustomers = Customer::query()
                ->where('status', 'active')
                ->whereNull('merged_into_id')
                ->where('price_list_id', $activeList->id)
                ->orderBy($isArabic ? 'name_ar' : 'name_en')
                ->limit(100)
                ->get(['id', 'name_ar', 'name_en', 'phone_display', 'customer_type']);

            $availableQuery = Customer::query()
                ->where('status', 'active')
                ->whereNull('merged_into_id')
                ->whereHas('createdStore', fn ($q) => $q->where('company_id', $companyId))
                ->where(fn ($q) => $q->whereNull('price_list_id')->orWhere('price_list_id', '!=', $activeList->id));

            if ($this->customerSearch !== '') {
                $term = '%'.trim($this->customerSearch).'%';
                $availableQuery->where(fn ($q) => $q
                    ->where('name_ar', 'like', $term)
                    ->orWhere('name_en', 'like', $term)
                    ->orWhere('phone_display', 'like', $term)
                    ->orWhere('phone_normalized', 'like', $term));
            }

            $availableCustomers = $availableQuery
                ->with('priceList:id,name_ar,name_en')
                ->orderBy($isArabic ? 'name_ar' : 'name_en')
                ->limit(25)
                ->get(['id', 'name_ar', 'name_en', 'phone_display', 'price_list_id']);
        }

        if ($this->showOverridesModal && $activeList !== null) {
            $existingOverrides = ProductPriceOverride::query()
                ->where('company_id', $companyId)
                ->where('price_list_id', $activeList->id)
                ->with(['product:id,item_code,name_ar,name_en', 'productUnit.unit:id,code,name_ar,name_en'])
                ->latest('id')
                ->limit(100)
                ->get();

            $productQuery = Product::query()->sellable();
            if ($this->overrideProductSearch !== '') {
                $term = '%'.trim($this->overrideProductSearch).'%';
                $selectedId = filled($this->overrideProductId) ? (int) $this->overrideProductId : null;
                $productQuery->where(function ($q) use ($term, $selectedId): void {
                    $q->where('name_ar', 'like', $term)->orWhere('name_en', 'like', $term)->orWhere('item_code', 'like', $term);
                    if ($selectedId !== null) {
                        $q->orWhere('products.id', $selectedId);
                    }
                });
            }
            $overrideProducts = $productQuery
                ->orderBy($isArabic ? 'name_ar' : 'name_en')
                ->orderBy('item_code')
                ->limit(200)
                ->get(['id', 'item_code', 'name_ar', 'name_en', 'sale_price']);

            if (filled($this->overrideProductId)) {
                $overrideUnits = ProductUnit::query()
                    ->where('product_id', (int) $this->overrideProductId)
                    ->where('is_sale_unit', true)
                    ->with('unit:id,code,name_ar,name_en')
                    ->orderByDesc('is_base_unit')
                    ->orderBy('id')
                    ->get();

                $selectedProduct = $overrideProducts->firstWhere('id', (int) $this->overrideProductId)
                    ?? Product::query()->sellable()->find((int) $this->overrideProductId);
                $selectedUnit = $overrideUnits->firstWhere('id', (int) $this->overrideUnitId);
                if ($selectedProduct !== null && $selectedUnit !== null) {
                    try {
                        $calculatedUnitPrice = app(PriceListResolver::class)->resolveForUnit($selectedProduct, $selectedUnit, $activeList)->finalPrice;
                    } catch (Throwable) {
                        $calculatedUnitPrice = null;
                    }
                }
            }
        }

        return [
            'lists' => $query->paginate(15),
            'previewPrice' => $previewPrice,
            'activeList' => $activeList,
            'assignedCustomers' => $assignedCustomers,
            'availableCustomers' => $availableCustomers,
            'assignedGroups' => $assignedGroups,
            'availableGroups' => $availableGroups,
            'existingOverrides' => $existingOverrides,
            'overrideProducts' => $overrideProducts,
            'overrideUnits' => $overrideUnits,
            'calculatedUnitPrice' => $calculatedUnitPrice,
        ];
    }
};
?>
@php
    $pt = static fn (string $ar, string $en): string => str_starts_with(app()->getLocale(), 'ar') ? $ar : $en;
    $resolver = app(PriceListResolver::class);
    $formatPct = static fn ($value): string => rtrim(rtrim(number_format(abs((float) $value), 2, '.', ''), '0'), '.');
@endphp
<x-app.page
    :title="$pt('قوائم الأسعار', 'Price lists')"
    :description="$pt('أنشئ قوائم أسعار (مثل: جملة، نصف جملة، مزارع) بنسبة خصم أو زيادة، واربط بها مجموعات العملاء ليُطبّق السعر تلقائيًا على كل عملاء المجموعة في نقطة البيع.', 'Create price lists (e.g. Wholesale, Farms) with a discount or markup and link customer groups so every customer in the group automatically gets that price in POS.')"
    :breadcrumbs="$pt('التسعير', 'Pricing')"
    max-width="7xl"
>
    <x-slot:actions>
        <div class="flex flex-wrap items-center gap-2">
            @can('pricing_labels.view')
                <flux:button href="{{ route('pricing.index') }}" variant="subtle" size="sm" icon="tag" wire:navigate>{{ $pt('تغيير أسعار المنتجات', 'Change product prices') }}</flux:button>
            @endcan
            @can('pricing_lists.manage')
                <flux:button type="button" variant="primary" size="sm" icon="plus" wire:click="openCreate">{{ $pt('إضافة قائمة أسعار', 'Add price list') }}</flux:button>
            @endcan
        </div>
    </x-slot:actions>

    <div class="space-y-5">
        @if (session('status'))
            <flux:callout variant="success" icon="check-circle">{{ session('status') }}</flux:callout>
        @endif

        <div class="flex flex-wrap items-end gap-3 rounded-xl border border-border bg-surface p-3">
            <div class="min-w-60 flex-1">
                <flux:input wire:model.live.debounce.300ms="search" size="sm" icon="magnifying-glass" :placeholder="$pt('ابحث باسم القائمة أو كودها...', 'Search list name or code...')" />
            </div>
            <div class="w-full sm:w-52">
                <flux:select wire:model.live="statusFilter" size="sm" aria-label="{{ $pt('الحالة', 'Status') }}">
                    <option value="all">{{ $pt('كل القوائم', 'All lists') }}</option>
                    <option value="active">{{ $pt('النشطة فقط', 'Active only') }}</option>
                    <option value="inactive">{{ $pt('المتوقفة فقط', 'Inactive only') }}</option>
                </flux:select>
            </div>
        </div>

        <div class="grid gap-4">
            @forelse ($lists as $list)
                @php
                    $pct = (float) $list->percentage_increase;
                    $examplePrice = null;
                    if (! $list->isBase() && $pct != 0.0) {
                        try {
                            $examplePrice = $resolver->calculate('1000', (string) $list->percentage_increase)['rounded'];
                        } catch (Throwable) {
                            $examplePrice = null;
                        }
                    }
                @endphp
                <article wire:key="price-list-{{ $list->id }}" class="rounded-2xl border border-border bg-surface p-5 shadow-xs">
                    <div class="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
                        <div class="space-y-2">
                            <div class="flex flex-wrap items-center gap-2.5">
                                <h2 class="text-lg font-bold text-text-primary">{{ HumanName::name($list) }}</h2>
                                @if ($list->isBase())
                                    <flux:badge color="sky" size="sm">{{ $pt('القائمة الأساسية (القطاعي)', 'Base list (Retail)') }}</flux:badge>
                                @elseif ($list->status === 'active')
                                    <flux:badge color="emerald" size="sm">{{ $pt('نشطة', 'Active') }}</flux:badge>
                                @else
                                    <flux:badge color="zinc" size="sm">{{ $pt('متوقفة', 'Inactive') }}</flux:badge>
                                @endif
                                <span class="text-xs text-text-muted" dir="ltr">{{ $list->code }}</span>
                            </div>

                            <div class="flex flex-wrap items-center gap-2 text-sm">
                                @if ($list->isBase())
                                    <span class="font-medium text-text-muted">{{ $pt('تُطبق تلقائيًا على كل العملاء الذين ليس لهم قائمة خاصة.', 'Applied automatically to all customers without a custom price list.') }}</span>
                                @elseif ($pct < 0)
                                    <span class="inline-flex items-center rounded-lg bg-emerald-50 px-2.5 py-1 font-semibold text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300">
                                        {{ $pt('خصم', 'Discount') }} {{ $formatPct($pct) }}% {{ $pt('عن السعر الأساسي', 'off base price') }}
                                    </span>
                                    @if ($examplePrice !== null)
                                        <span class="text-xs text-text-muted">({{ $pt('مثال: 1,000 ج.م ←', 'e.g. 1,000 →') }} <strong class="text-text-primary" dir="ltr">{{ number_format((float) $examplePrice, 0) }}</strong> {{ $pt('ج.م', 'EGP') }})</span>
                                    @endif
                                @elseif ($pct > 0)
                                    <span class="inline-flex items-center rounded-lg bg-amber-50 px-2.5 py-1 font-semibold text-amber-800 dark:bg-amber-950/40 dark:text-amber-300">
                                        {{ $pt('زيادة', 'Markup') }} {{ $formatPct($pct) }}% {{ $pt('على السعر الأساسي', 'above base price') }}
                                    </span>
                                    @if ($examplePrice !== null)
                                        <span class="text-xs text-text-muted">({{ $pt('مثال: 1,000 ج.م ←', 'e.g. 1,000 →') }} <strong class="text-text-primary" dir="ltr">{{ number_format((float) $examplePrice, 0) }}</strong> {{ $pt('ج.م', 'EGP') }})</span>
                                    @endif
                                @else
                                    <span class="inline-flex items-center rounded-lg bg-surface-muted px-2.5 py-1 font-medium text-text-primary">
                                        {{ $pt('أسعار مخصصة يدويًا لكل منتج (نفس السعر الأساسي لما لم يُخصّص)', 'Manual per-product prices (base price otherwise)') }}
                                    </span>
                                @endif
                            </div>

                            <div class="flex flex-wrap items-center gap-4 text-xs text-text-muted">
                                @if (! $list->isBase())
                                    <span><strong class="text-text-primary">{{ $list->customer_groups_count }}</strong> {{ $pt('مجموعة عملاء', 'customer groups') }}</span>
                                    @if ($list->customers_count > 0)
                                        <span><strong class="text-text-primary">{{ $list->customers_count }}</strong> {{ $pt('عميل منفرد', 'individual customers') }}</span>
                                    @endif
                                @endif
                                <span><strong class="text-text-primary">{{ $list->overrides_count }}</strong> {{ $pt('صنف بسعر مخصص', 'custom product prices') }}</span>
                                @if ($list->effective_from || $list->effective_to)
                                    <span dir="ltr">{{ $list->effective_from?->toDateString() ?? '…' }} → {{ $list->effective_to?->toDateString() ?? '…' }}</span>
                                @else
                                    <span>{{ $pt('سارية دائمًا', 'Always active') }}</span>
                                @endif
                            </div>

                            @if (! $list->isBase() && $list->customerGroups->isNotEmpty())
                                <div class="flex flex-wrap items-center gap-1.5 pt-0.5 text-xs">
                                    <span class="text-text-muted">{{ $pt('المجموعات المربوطة:', 'Linked groups:') }}</span>
                                    @foreach ($list->customerGroups as $linkedGroup)
                                        <flux:badge color="sky" size="sm">{{ HumanName::name($linkedGroup) }}</flux:badge>
                                    @endforeach
                                </div>
                            @endif
                        </div>

                        <div class="flex flex-wrap items-center gap-2">
                            @if ($list->isBase())
                                @can('pricing_labels.view')
                                    <flux:button href="{{ route('pricing.index') }}" variant="subtle" size="sm" icon="tag" wire:navigate>{{ $pt('تغيير أسعار المنتجات', 'Change product prices') }}</flux:button>
                                @endcan
                            @else
                                @can('pricing_lists.assign')
                                    <flux:button type="button" size="sm" variant="primary" icon="user-group" wire:click="openGroups({{ $list->id }})">
                                        {{ $pt('مجموعات العملاء', 'Customer groups') }} ({{ $list->customer_groups_count }})
                                    </flux:button>
                                @endcan
                                @can('pricing_lists.overrides')
                                    <flux:button type="button" size="sm" variant="subtle" icon="tag" wire:click="openOverrides({{ $list->id }})">
                                        {{ $pt('أسعار مخصصة للأصناف', 'Custom product prices') }} ({{ $list->overrides_count }})
                                    </flux:button>
                                @endcan
                                @can('pricing_lists.assign')
                                    <flux:button type="button" size="sm" variant="ghost" wire:click="openCustomers({{ $list->id }})">
                                        {{ $pt('عملاء منفردون', 'Individual customers') }}@if($list->customers_count > 0) ({{ $list->customers_count }})@endif
                                    </flux:button>
                                @endcan
                                @can('pricing_lists.manage')
                                    <flux:button type="button" size="sm" variant="ghost" icon="pencil-square" wire:click="openEdit({{ $list->id }})">{{ $pt('تعديل', 'Edit') }}</flux:button>
                                @endcan
                            @endif
                        </div>
                    </div>
                </article>
            @empty
                <x-state.empty :title="$pt('لا توجد قوائم أسعار مطابقة للبحث.', 'No price lists match your search.')" />
            @endforelse
        </div>

        {{ $lists->links() }}
    </div>

    {{-- Create / Edit Price List Modal --}}
    @if ($showForm)
        <flux:modal wire:model="showForm" name="price-list-form" class="md:w-[40rem]">
            <form wire:submit="save" class="space-y-4">
                <div>
                    <flux:heading size="lg">{{ $editingId ? $pt('تعديل قائمة الأسعار', 'Edit price list') : $pt('إضافة قائمة أسعار جديدة', 'Add new price list') }}</flux:heading>
                    <flux:text class="mt-1">{{ $pt('اختر اسم القائمة ونسبة الخصم أو الزيادة عن السعر الأساسي، ثم اربط بها العملاء.', 'Set the tier name and discount/markup from the base price, then assign customers.') }}</flux:text>
                </div>

                @error('listForm')
                    <flux:callout variant="danger" icon="exclamation-triangle">{{ $message }}</flux:callout>
                @enderror

                @if (! $editingId)
                    <div class="space-y-1.5">
                        <span class="text-xs font-medium text-text-muted">{{ $pt('اختصارات جاهزة (اختياري):', 'Quick presets (optional):') }}</span>
                        <div class="flex flex-wrap gap-2">
                            <flux:button type="button" size="xs" variant="subtle" wire:click="applyPreset('أسعار الجملة', 'Wholesale', 'discount', '5')">{{ $pt('جملة (-5%)', 'Wholesale (-5%)') }}</flux:button>
                            <flux:button type="button" size="xs" variant="subtle" wire:click="applyPreset('نصف جملة', 'Semi-wholesale', 'discount', '3')">{{ $pt('نصف جملة (-3%)', 'Semi-wholesale (-3%)') }}</flux:button>
                            <flux:button type="button" size="xs" variant="subtle" wire:click="applyPreset('أسعار المزارع', 'Farms', 'discount', '7')">{{ $pt('مزارع (-7%)', 'Farms (-7%)') }}</flux:button>
                            <flux:button type="button" size="xs" variant="subtle" wire:click="applyPreset('أسعار التجار', 'Dealers', 'discount', '10')">{{ $pt('تجار (-10%)', 'Dealers (-10%)') }}</flux:button>
                        </div>
                    </div>
                @endif

                <flux:input wire:model="form.name_ar" :label="$pt('اسم القائمة', 'List name')" :placeholder="$pt('مثال: أسعار الجملة', 'e.g. Wholesale')" required />

                <div class="grid gap-3 sm:grid-cols-2">
                    <flux:select wire:model.live="pricingMode" :label="$pt('نوع التسعير', 'Pricing rule')">
                        <option value="discount">{{ $pt('خصم % عن السعر الأساسي', 'Discount % off base price') }}</option>
                        <option value="markup">{{ $pt('زيادة % على السعر الأساسي', 'Markup % above base price') }}</option>
                        <option value="custom">{{ $pt('أسعار مخصصة يدويًا فقط', 'Manual product prices only') }}</option>
                    </flux:select>

                    @if ($pricingMode !== 'custom')
                        <flux:input
                            wire:model.live.debounce.200ms="percentMagnitude"
                            type="number"
                            step="0.01"
                            min="0.01"
                            max="9999"
                            inputmode="decimal"
                            :label="$pricingMode === 'discount' ? $pt('نسبة الخصم (%)', 'Discount (%)') : $pt('نسبة الزيادة (%)', 'Markup (%)')"
                            required
                        />
                    @endif
                </div>

                @if ($previewPrice !== null && $pricingMode !== 'custom')
                    <div class="rounded-xl border border-emerald-200 bg-emerald-50/70 px-3.5 py-2.5 text-sm dark:border-emerald-900 dark:bg-emerald-950/30">
                        <div>
                            {{ $pt('معاينة:', 'Preview:') }}
                            {{ $pt('منتج سعره الأساسي', 'Base price') }} <strong dir="ltr">1,000</strong> {{ $pt('ج.م', 'EGP') }}
                            ← <strong class="text-emerald-800 dark:text-emerald-300" dir="ltr">{{ number_format((float) $previewPrice, 0) }}</strong> {{ $pt('ج.م', 'EGP') }}
                        </div>
                        <div class="mt-0.5 text-xs text-text-muted">{{ $pt('يُقرّب السعر المحسوب بالنسبة تلقائيًا لأقرب 5 ج.م للأعلى.', 'Percentage prices round up to the nearest 5 EGP automatically.') }}</div>
                    </div>
                @endif

                <details class="rounded-xl border border-border bg-surface-muted/40 px-3.5 py-2 text-sm">
                    <summary class="cursor-pointer select-none font-medium text-text-muted hover:text-text-primary">{{ $pt('خيارات إضافية (الحالة، التواريخ، ملاحظات)', 'Optional settings (status, dates, notes)') }}</summary>
                    <div class="mt-3 grid gap-3 border-t border-border/70 pt-3 sm:grid-cols-2">
                        <flux:select wire:model="form.status" :label="$pt('الحالة', 'Status')">
                            <option value="active">{{ $pt('نشطة', 'Active') }}</option>
                            <option value="inactive">{{ $pt('متوقفة', 'Inactive') }}</option>
                        </flux:select>
                        <flux:input wire:model="form.name_en" :label="$pt('الاسم بالإنجليزية (اختياري)', 'English name (optional)')" />
                        <flux:input wire:model="form.effective_from" type="date" :label="$pt('سارية من تاريخ', 'Effective from')" />
                        <flux:input wire:model="form.effective_to" type="date" :label="$pt('سارية حتى تاريخ', 'Effective to')" />
                    </div>
                    <div class="mt-3">
                        <flux:textarea wire:model="form.notes" rows="2" :label="$pt('ملاحظات', 'Notes')" />
                    </div>
                </details>

                <div class="flex justify-end gap-2 pt-2">
                    <flux:button type="button" wire:click="$set('showForm', false)">{{ __('Cancel') }}</flux:button>
                    <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="save">
                        <span wire:loading.remove wire:target="save">{{ $pt('حفظ القائمة', 'Save list') }}</span>
                        <span wire:loading wire:target="save">{{ $pt('جاري الحفظ...', 'Saving...') }}</span>
                    </flux:button>
                </div>
            </form>
        </flux:modal>
    @endif

    {{-- Manage Customers Modal --}}
    @if ($showCustomersModal && $activeList)
        <flux:modal wire:model="showCustomersModal" name="price-list-customers" class="md:w-[46rem]">
            <div class="space-y-4">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <flux:heading size="lg">{{ $pt('عملاء قائمة', 'Customers in') }} «{{ HumanName::name($activeList) }}»</flux:heading>
                        <flux:text class="mt-1">{{ $pt('أي عميل تضيفه هنا سيأخذ أسعار هذه القائمة تلقائيًا بمجرد اختياره في نقطة البيع.', 'Customers added here automatically receive this list’s prices in POS.') }}</flux:text>
                    </div>
                    <flux:button size="sm" variant="ghost" wire:click="$set('showCustomersModal', false)">{{ __('Close') }}</flux:button>
                </div>

                @error('customerAssign')
                    <flux:callout variant="danger" icon="exclamation-triangle">{{ $message }}</flux:callout>
                @enderror

                @if (! $activeList->isEffective())
                    <flux:callout variant="warning" icon="exclamation-triangle">{{ $pt('هذه القائمة غير مفعلة حاليًا؛ لن يمكن ربط عملاء جدد بها حتى يتم تفعيلها.', 'This list is currently inactive or outside its validity dates; activate it before assigning customers.') }}</flux:callout>
                @endif

                <div class="rounded-xl border border-border bg-surface-muted/30 p-3.5 space-y-3">
                    <flux:input
                        wire:model.live.debounce.250ms="customerSearch"
                        size="sm"
                        icon="magnifying-glass"
                        :label="$pt('إضافة عميل للقائمة', 'Add customer to list')"
                        :placeholder="$pt('ابحث باسم العميل أو رقم الموبايل...', 'Search customer name or phone...')"
                    />
                    <div class="max-h-52 divide-y divide-border overflow-y-auto rounded-lg border border-border bg-surface">
                        @forelse ($availableCustomers as $customer)
                            <div wire:key="avail-customer-{{ $customer->id }}" class="flex items-center justify-between gap-3 px-3 py-2 text-sm">
                                <div class="min-w-0">
                                    <div class="truncate font-medium">{{ HumanName::name($customer) }}</div>
                                    <div class="flex flex-wrap items-center gap-2 text-xs text-text-muted">
                                        @if (filled($customer->phone_display))
                                            <span dir="ltr">{{ $customer->phone_display }}</span>
                                        @endif
                                        @if ($customer->priceList)
                                            <span>· {{ $pt('حاليًا:', 'Currently:') }} {{ HumanName::name($customer->priceList) }}</span>
                                        @endif
                                    </div>
                                </div>
                                <flux:button type="button" size="xs" variant="primary" wire:click="assignCustomer({{ $customer->id }})" :disabled="! $activeList->isEffective()">
                                    {{ $pt('+ إضافة للقائمة', '+ Add') }}
                                </flux:button>
                            </div>
                        @empty
                            <div class="px-3 py-4 text-center text-xs text-text-muted">{{ $pt('لا يوجد عملاء متاحون مطابقون للبحث.', 'No matching available customers.') }}</div>
                        @endforelse
                    </div>
                </div>

                <div class="space-y-2">
                    <h3 class="text-sm font-bold text-text-primary">{{ $pt('العملاء المربوطون حاليًا', 'Currently assigned customers') }} ({{ $assignedCustomers->count() }})</h3>
                    <div class="max-h-56 divide-y divide-border overflow-y-auto rounded-xl border border-border bg-surface">
                        @forelse ($assignedCustomers as $customer)
                            <div wire:key="assigned-customer-{{ $customer->id }}" class="flex items-center justify-between gap-3 px-3 py-2.5 text-sm">
                                <div class="min-w-0">
                                    <div class="truncate font-semibold">{{ HumanName::name($customer) }}</div>
                                    @if (filled($customer->phone_display))
                                        <div class="text-xs text-text-muted" dir="ltr">{{ $customer->phone_display }}</div>
                                    @endif
                                </div>
                                <flux:button type="button" size="xs" variant="ghost" wire:click="removeCustomer({{ $customer->id }})">
                                    {{ $pt('إزالة', 'Remove') }}
                                </flux:button>
                            </div>
                        @empty
                            <div class="px-3 py-5 text-center text-xs text-text-muted">{{ $pt('لا يوجد عملاء مربوطون بهذه القائمة بعد.', 'No customers assigned to this list yet.') }}</div>
                        @endforelse
                    </div>
                </div>
            </div>
        </flux:modal>
    @endif

    {{-- Custom Product Prices Modal --}}
    @if ($showOverridesModal && $activeList)
        <flux:modal wire:model="showOverridesModal" name="price-list-overrides" class="md:w-[50rem]">
            <div class="space-y-4">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <flux:heading size="lg">{{ $pt('أسعار مخصصة داخل', 'Custom prices in') }} «{{ HumanName::name($activeList) }}»</flux:heading>
                        <flux:text class="mt-1">{{ $pt('ضع سعرًا ثابتًا لأي منتج في هذه القائمة بدل الحساب بالنسبة.', 'Set a fixed price for specific products in this list instead of the automatic percentage.') }}</flux:text>
                    </div>
                    <flux:button size="sm" variant="ghost" wire:click="$set('showOverridesModal', false)">{{ __('Close') }}</flux:button>
                </div>

                @error('overrideForm')
                    <flux:callout variant="danger" icon="exclamation-triangle">{{ $message }}</flux:callout>
                @enderror

                <form wire:submit="saveOverride" class="space-y-3 rounded-xl border border-border bg-surface-muted/30 p-4">
                    <div class="space-y-2">
                        <flux:input
                            wire:model.live.debounce.250ms="overrideProductSearch"
                            x-on:keydown.enter.prevent
                            size="sm"
                            icon="magnifying-glass"
                            :label="$pt('اختر المنتج', 'Select product')"
                            :placeholder="$pt('ابحث باسم المنتج أو الكود...', 'Search product name or code...')"
                        />
                        <flux:select wire:model.live="overrideProductId" aria-label="{{ $pt('المنتج', 'Product') }}">
                            <option value="">{{ $pt('— اختر المنتج —', '— Choose product —') }}</option>
                            @foreach ($overrideProducts as $product)
                                <option wire:key="override-product-{{ $product->id }}" value="{{ $product->id }}">{{ HumanName::text($product) }}</option>
                            @endforeach
                        </flux:select>
                        <flux:error name="overrideProductId" />
                    </div>

                    <div class="grid items-end gap-3 sm:grid-cols-2">
                        @if ($overrideUnits->count() > 1)
                            <div>
                                <flux:select wire:model.live="overrideUnitId" :label="$pt('وحدة البيع', 'Unit')">
                                    @foreach ($overrideUnits as $u)
                                        <option value="{{ $u->id }}">{{ HumanName::name($u->unit) }}</option>
                                    @endforeach
                                </flux:select>
                                <flux:error name="overrideUnitId" />
                            </div>
                        @elseif ($overrideUnits->count() === 1)
                            <input type="hidden" wire:model="overrideUnitId" />
                            <div>
                                <span class="text-xs font-medium text-text-muted">{{ $pt('وحدة البيع', 'Unit') }}</span>
                                <div class="mt-1 flex h-10 items-center rounded-lg border border-border bg-surface px-3 text-sm font-medium">{{ HumanName::name($overrideUnits->first()->unit) }}</div>
                            </div>
                        @endif

                        <div>
                            <flux:input
                                wire:model="overrideAmount"
                                type="number"
                                step="0.01"
                                min="0.01"
                                inputmode="decimal"
                                :label="$pt('السعر المخصص (ج.م)', 'Custom price (EGP)')"
                                :placeholder="$pt('مثال: 1100', 'e.g. 1100')"
                            />
                        </div>
                    </div>

                    @if ($calculatedUnitPrice !== null)
                        <div class="text-xs text-text-muted">
                            {{ $pt('السعر التلقائي الحالي في هذه القائمة:', 'Current automatic price in this list:') }}
                            <strong class="text-text-primary" dir="ltr">{{ number_format((float) $calculatedUnitPrice, 2) }} {{ $pt('ج.م', 'EGP') }}</strong>
                        </div>
                    @endif

                    <div class="flex flex-wrap items-end gap-3">
                        <div class="min-w-56 flex-1">
                            <flux:input wire:model="overrideNote" size="sm" :label="$pt('ملاحظة (اختياري)', 'Note (optional)')" :placeholder="$pt('مثال: عرض خاص للجملة', 'e.g. Special wholesale price')" />
                        </div>
                        <flux:button type="submit" size="sm" variant="primary" icon="check" wire:loading.attr="disabled" wire:target="saveOverride">
                            {{ $pt('حفظ السعر المخصص', 'Save custom price') }}
                        </flux:button>
                    </div>
                </form>

                <div class="space-y-2">
                    <h3 class="text-sm font-bold text-text-primary">{{ $pt('الأسعار المخصصة الحالية', 'Current custom prices') }} ({{ $existingOverrides->count() }})</h3>
                    <div class="max-h-60 divide-y divide-border overflow-y-auto rounded-xl border border-border bg-surface">
                        @forelse ($existingOverrides as $override)
                            <div wire:key="override-row-{{ $override->id }}" class="flex items-center justify-between gap-3 px-3 py-2.5 text-sm">
                                <div class="min-w-0">
                                    <div class="truncate font-semibold">{{ HumanName::name($override->product) }}</div>
                                    <div class="flex flex-wrap items-center gap-2 text-xs text-text-muted">
                                        @if ($override->productUnit?->unit)
                                            <span>{{ HumanName::name($override->productUnit->unit) }}</span>
                                        @endif
                                        @if (filled($override->product?->item_code))
                                            <span dir="ltr">· {{ $override->product->item_code }}</span>
                                        @endif
                                    </div>
                                </div>
                                <div class="flex items-center gap-3">
                                    <strong dir="ltr">{{ number_format((float) $override->amount, 2) }} {{ $pt('ج.م', 'EGP') }}</strong>
                                    <flux:button type="button" size="xs" variant="ghost" wire:click="removeOverride({{ $override->id }})">{{ $pt('حذف', 'Remove') }}</flux:button>
                                </div>
                            </div>
                        @empty
                            <div class="px-3 py-5 text-center text-xs text-text-muted">{{ $pt('لا توجد أسعار مخصصة؛ كل المنتجات تحسب تلقائيًا حسب نسبة القائمة.', 'No custom prices yet; all products follow the list percentage.') }}</div>
                        @endforelse
                    </div>
                </div>
            </div>
        </flux:modal>
    @endif

    {{-- Manage Customer Groups Modal --}}
    @if ($showGroupsModal && $activeList)
        <flux:modal wire:model="showGroupsModal" name="price-list-groups" class="md:w-[46rem]">
            <div class="space-y-4">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <flux:heading size="lg">{{ $pt('مجموعات العملاء في قائمة', 'Customer groups in') }} «{{ HumanName::name($activeList) }}»</flux:heading>
                        <flux:text class="mt-1">{{ $pt('أي عميل داخل هذه المجموعات سيأخذ أسعار القائمة تلقائيًا في نقطة البيع دون الحاجة لربطه بشكل منفرد.', 'Every customer in these groups automatically gets this list’s prices in POS without per-customer setup.') }}</flux:text>
                    </div>
                    <flux:button size="sm" variant="ghost" wire:click="$set('showGroupsModal', false)">{{ __('Close') }}</flux:button>
                </div>

                @error('groupAssign')
                    <flux:callout variant="danger" icon="exclamation-triangle">{{ $message }}</flux:callout>
                @enderror

                @if (! $activeList->isEffective())
                    <flux:callout variant="warning" icon="exclamation-triangle">{{ $pt('هذه القائمة غير مفعلة حاليًا؛ فعّلها أولًا لتتمكن من ربط مجموعات العملاء بها.', 'This list is currently inactive or outside its validity dates; activate it before linking groups.') }}</flux:callout>
                @endif

                <div class="rounded-xl border border-border bg-surface-muted/30 p-3.5 space-y-3">
                    <flux:input
                        wire:model.live.debounce.250ms="groupSearch"
                        size="sm"
                        icon="magnifying-glass"
                        :label="$pt('ربط مجموعة عملاء بالقائمة', 'Link a customer group')"
                        :placeholder="$pt('ابحث باسم المجموعة أو كودها...', 'Search group name or code...')"
                    />
                    <div class="max-h-52 divide-y divide-border overflow-y-auto rounded-lg border border-border bg-surface">
                        @forelse ($availableGroups as $group)
                            <div wire:key="avail-group-{{ $group->id }}" class="flex items-center justify-between gap-3 px-3 py-2 text-sm">
                                <div class="min-w-0">
                                    <div class="truncate font-medium">{{ HumanName::name($group) }}</div>
                                    <div class="flex flex-wrap items-center gap-2 text-xs text-text-muted">
                                        <span>{{ $group->active_customers_count }} {{ $pt('عميل', 'customers') }}</span>
                                        @if ($group->priceList)
                                            <span>· {{ $pt('حاليًا:', 'Currently:') }} {{ HumanName::name($group->priceList) }}</span>
                                        @endif
                                    </div>
                                </div>
                                <flux:button type="button" size="xs" variant="primary" wire:click="assignGroup({{ $group->id }})" :disabled="! $activeList->isEffective()">
                                    {{ $pt('+ ربط المجموعة', '+ Link group') }}
                                </flux:button>
                            </div>
                        @empty
                            <div class="px-3 py-4 text-center text-xs text-text-muted">{{ $pt('لا توجد مجموعات عملاء متاحة مطابقة للبحث.', 'No matching available customer groups.') }}</div>
                        @endforelse
                    </div>
                </div>

                <div class="space-y-2">
                    <h3 class="text-sm font-bold text-text-primary">{{ $pt('المجموعات المربوطة حاليًا', 'Currently linked groups') }} ({{ $assignedGroups->count() }})</h3>
                    <div class="max-h-56 divide-y divide-border overflow-y-auto rounded-xl border border-border bg-surface">
                        @forelse ($assignedGroups as $group)
                            <div wire:key="assigned-group-{{ $group->id }}" class="flex items-center justify-between gap-3 px-3 py-2.5 text-sm">
                                <div class="min-w-0">
                                    <div class="truncate font-semibold">{{ HumanName::name($group) }}</div>
                                    <div class="text-xs text-text-muted">{{ $group->active_customers_count }} {{ $pt('عميل في المجموعة', 'customers in group') }}</div>
                                </div>
                                <flux:button type="button" size="xs" variant="ghost" wire:click="removeGroup({{ $group->id }})">
                                    {{ $pt('إزالة', 'Unlink') }}
                                </flux:button>
                            </div>
                        @empty
                            <div class="px-3 py-5 text-center text-xs text-text-muted">{{ $pt('لا توجد مجموعات مربوطة بهذه القائمة بعد.', 'No customer groups linked to this list yet.') }}</div>
                        @endforelse
                    </div>
                </div>
            </div>
        </flux:modal>
    @endif
</x-app.page>
