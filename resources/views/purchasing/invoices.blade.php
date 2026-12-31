<?php

use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\Brand;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Actions\AddBarcodeAction;
use App\Modules\Catalog\Actions\SaveProductAction;
use App\Modules\Catalog\Actions\ReserveProductIdentityAction;
use App\Modules\Catalog\Models\Supplier;
use App\Modules\Catalog\Support\ProductPricingContract;
use App\Modules\Platform\Models\Store;
use App\Modules\Platform\Models\BranchSellingStore;
use App\Modules\Platform\Models\Company;
use App\Modules\Platform\Support\DefaultOperatingContext;
use App\Modules\Platform\Support\PaymentMethodSemantics;
use App\Modules\Purchasing\Actions\AdjustPurchaseInvoicePaymentAction;
use App\Modules\Purchasing\Actions\AmendPurchaseInvoiceAction;
use App\Modules\Purchasing\Actions\ApprovePurchaseInvoiceAction;
use App\Modules\Purchasing\Actions\CancelPurchaseInvoiceAction;
use App\Modules\Purchasing\Actions\RejectPurchaseInvoiceAction;
use App\Modules\Purchasing\Actions\ReversePurchaseInvoiceAction;
use App\Modules\Purchasing\Actions\SaveAndPostPurchaseInvoiceAction;
use App\Modules\Purchasing\Actions\SavePurchaseDistributionAction;
use App\Modules\Purchasing\Actions\DeletePurchaseDraftAction;
use App\Modules\Purchasing\Models\PurchaseInvoice;
use App\Modules\Purchasing\Models\SupplierPayment;
use App\Modules\Purchasing\Queries\SupplierProductPrice;
use App\Modules\Purchasing\Services\PurchaseInvoiceCalculator;
use App\Modules\Pricing\Services\PriceListResolver;
use App\Modules\Retail\Enums\ShiftState;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Purchase Invoices')] class extends Component
{
    use WithPagination;

    public bool $showReceiving = false;

    public array $receivedQuantities = [];

    /** Owner-approved: optional supplier payment recorded together with the approval. */
    public string $payNowAmount = '';

    public string $payNowMethodId = '';

    public string $payNowCashAccountId = '';

    public function updatedPayNowMethodId(): void
    {
        $this->syncElectronicCashAccount($this->payNowMethodId, $this->payNowCashAccountId);
    }

    public function updatedPaymentAdjustMethodId(): void
    {
        $adjustInvoice = $this->paymentAdjustInvoiceId ? PurchaseInvoice::query()->with('store')->find($this->paymentAdjustInvoiceId) : null;
        $this->syncElectronicCashAccount(
            $this->paymentAdjustMethodId,
            $this->paymentAdjustCashAccountId,
            $adjustInvoice?->store?->company_id ? (int) $adjustInvoice->store->company_id : null,
            $adjustInvoice?->currency_code ? strtoupper((string) $adjustInvoice->currency_code) : null,
        );
    }

    private function syncElectronicCashAccount(string $methodId, string &$targetAccountId, ?int $companyId = null, ?string $currency = null): void
    {
        $method = filled($methodId)
            ? \App\Modules\Platform\Models\PaymentMethod::query()->where('status', 'active')->find((int) $methodId)
            : null;
        $requiredType = PaymentMethodSemantics::requiredCashAccountType($method?->type);
        if ($requiredType === null) {
            $targetAccountId = '';

            return;
        }
        $actor = auth()->user();
        if ($companyId === null && $actor instanceof User) {
            $store = filled($this->invoiceForm['store_id'] ?? '')
                ? Store::query()->visibleTo($actor)->find((int) $this->invoiceForm['store_id'])
                : ($this->showReceiving && $this->editingInvoiceId ? PurchaseInvoice::query()->with('store')->find($this->editingInvoiceId)?->store : null);
            $companyId = $store?->company_id ? (int) $store->company_id : null;
        }
        $currency = strtoupper(trim((string) ($currency ?: ($this->invoiceForm['currency_code'] ?? '') ?: 'EGP')));
        $accounts = \App\Modules\CashControl\Models\CashAccount::query()
            ->when($companyId !== null && $companyId > 0, fn ($q) => $q->where('company_id', $companyId))
            ->where('type', $requiredType)
            ->where('status', 'active')
            ->whereRaw('UPPER(currency_code) = ?', [$currency])
            ->orderBy('id')
            ->get(['id']);
        $targetAccountId = $accounts->count() === 1 ? (string) $accounts->first()->id : '';
    }

    /** Accepted free bonus quantity per invoice line (base units). */
    public array $receivedBonusQuantities = [];

    public string $search = '';

    public string $statusFilter = 'all';

    public string $supplierFilter = 'all';

    #[\Livewire\Attributes\Locked]
    public string $storeFilter = 'all';

    public string $dateFrom = '';

    public string $dateTo = '';

    public bool $showFormModal = false;

    public bool $showTransitionModal = false;

    public ?int $transitionInvoiceId = null;

    public string $transitionType = '';

    public string $transitionReason = '';

    public ?int $editingInvoiceId = null;

    /** Amendment mode: reverse an approved invoice and post its edited replacement atomically. */
    public ?int $amendingInvoiceId = null;

    public string $amendingInvoiceNumber = '';

    public string $amendReason = '';

    public bool $amendPaymentLocked = false;

    public ?string $amendLockedPaymentSummary = null;

    /** Cash-payment-only adjustment modal (does not touch items, stock, or WAC). */
    public bool $showPaymentAdjustModal = false;

    public ?int $paymentAdjustInvoiceId = null;

    public string $paymentAdjustInvoiceNumber = '';

    public string $paymentAdjustInvoiceTotal = '0.00';

    public string $paymentAdjustCurrency = 'EGP';

    public ?string $paymentAdjustCurrentSummary = null;

    public bool $paymentAdjustLocked = false;

    public string $paymentAdjustAmount = '';

    public string $paymentAdjustMethodId = '';

    public string $paymentAdjustCashAccountId = '';

    public string $paymentAdjustReason = '';

    /** Idempotency token of the open new-invoice form: a repeated submit cannot post twice. */
    public string $formToken = '';

    public array $invoiceForm = [
        'supplier_id' => '',
        'store_id' => '',
        'purchase_order_id' => '',
        'supplier_reference' => '',
        'invoice_date' => '',
        'currency_code' => '',
        'notes' => '',
        'lock_version' => 0,
    ];

    public array $lineItems = [];

    /** @var array<int, array{charge_type: string, amount: string, accounting_treatment: string, notes: string}> */
    public array $invoiceCharges = [];
    public string $itemEntry = '';
    public bool $supplierProductsOnly = false;
    public string $confirmedSupplierId = '';
    public string $pendingSupplierId = '';
    public bool $showSupplierChangeConfirmation = false;
    public string $productSearch = '';
    public int $productSearchRequest = 0;
    public bool $showQuickProduct = false;
    public ?int $quickProductLineIndex = null;
    public array $quickProduct = [
        'barcode_registration_type' => 'international',
        'barcode' => '',
        'model_number' => '',
        'name_ar' => '',
        'name_en' => '',
        'category_id' => '',
        'brand_id' => '',
        'preferred_supplier_id' => '',
        'product_type' => 'standard',
        'status' => 'active',
        'average_cost' => '',
        'sale_price' => '',
        'open_price' => false,
    ];
    public bool $showDistribution = false;

    public function mount(): void
    {
        Gate::authorize('purchase_invoices_supplier_returns.view');
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);
        $defaultWarehouse = app(DefaultOperatingContext::class)->configuredWarehouse($actor);
        $this->storeFilter = $defaultWarehouse === null || request()->boolean('all_locations') ? 'all' : (string) $defaultWarehouse->id;
        $this->invoiceForm['invoice_date'] = now()->toDateString();

        if (request()->boolean('create') && Gate::allows('purchase_invoices.draft')) {
            $this->openCreateModal();
        }
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingStatusFilter(): void
    {
        $this->resetPage();
    }

    public function updatedSupplierFilter(): void { $this->resetPage(); }

    public function updatedDateFrom(): void { $this->resetPage(); }

    public function updatedDateTo(): void { $this->resetPage(); }

    public function openCreateModal(): void
    {
        Gate::authorize('purchase_invoices.draft');
        $this->resetValidation();
        $this->editingInvoiceId = null;
        $this->amendingInvoiceId = null;
        $this->amendingInvoiceNumber = '';
        $this->amendReason = '';
        $this->amendPaymentLocked = false;
        $this->amendLockedPaymentSummary = null;
        $this->invoiceForm = [
            'supplier_id' => '',
            'store_id' => '',
            'purchase_order_id' => '',
            'supplier_reference' => '',
            'invoice_date' => now()->toDateString(),
            'currency_code' => '',
            'notes' => '',
            'lock_version' => 0,
        ];
        $this->lineItems = [$this->emptyLine()];
        $this->invoiceCharges = [];
        $this->formToken = (string) \Illuminate\Support\Str::uuid();
        $this->payNowAmount = '';
        $this->payNowMethodId = '';
        $this->payNowCashAccountId = '';
        $this->confirmedSupplierId = '';
        $this->pendingSupplierId = '';
        $this->supplierProductsOnly = false;
        $actor = Auth::user();
        $warehouse = app(DefaultOperatingContext::class)->configuredWarehouse($actor);
        $this->invoiceForm['store_id'] = (string) ($warehouse?->id ?? '');
        $this->updatedInvoiceFormStoreId();
        $this->showFormModal = true;
    }

    public function updatedInvoiceFormStoreId(): void
    {
        $actor = Auth::user();
        $store = $actor instanceof User && filled($this->invoiceForm['store_id'])
            ? Store::query()->visibleTo($actor)->find((int) $this->invoiceForm['store_id'])
            : null;
        $this->invoiceForm['currency_code'] = $store?->company_id
            ? (string) Company::query()->whereKey($store->company_id)->value('currency_code')
            : '';
    }

    public function contextualSalePrice(int $productId, string $basePrice): ?string
    {
        $actor = Auth::user();
        $warehouse = $actor instanceof User && filled($this->invoiceForm['store_id'])
            ? Store::query()->visibleTo($actor)->with('branch.defaultPriceList')->find((int) $this->invoiceForm['store_id'])
            : null;
        $product = $warehouse !== null ? Product::query()->sellable()->availableToCompany((int) $warehouse->company_id)->find($productId) : null;
        if ($warehouse?->branch === null || $product === null || ! $actor instanceof User) {
            return null;
        }
        $outlet = $this->labelOutlet();
        if ($outlet === null) {
            return null;
        }
        try {
            $resolver = app(PriceListResolver::class);
            $list = $resolver->listForOutlet($outlet);

            return $resolver->resolveWithBasePrice($product, $list, $basePrice)->finalPrice;
        } catch (\Throwable) {
            return null;
        }
    }

    private function labelOutlet(): ?Store
    {
        $actor = Auth::user();
        if (! $actor instanceof User || blank($this->invoiceForm['store_id'])) {
            return null;
        }
        $warehouse = Store::query()->visibleTo($actor)->find((int) $this->invoiceForm['store_id']);
        if ($warehouse?->branch_id === null) {
            return null;
        }
        $mappings = BranchSellingStore::query()->where('branch_id', $warehouse->branch_id)
            ->where('status', 'active')->limit(2)->get();
        if ($mappings->count() > 1) {
            return null;
        }
        if ($mappings->count() === 1) {
            $mapping = $mappings->first();
            if ($mapping->effective_from?->isFuture() || ($mapping->effective_to !== null && $mapping->effective_to->lessThanOrEqualTo(now()))) {
                return null;
            }

            return Store::query()->visibleTo($actor)->whereKey($mapping->store_id)->where('branch_id', $warehouse->branch_id)
                ->where('status', 'active')->where('type', 'selling')->with(['branch.defaultPriceList', 'priceList'])->first();
        }
        $outlets = Store::query()->visibleTo($actor)->where('status', 'active')->where('type', 'selling')
            ->where('branch_id', $warehouse->branch_id)->with(['branch.defaultPriceList', 'priceList'])->limit(2)->get();

        return $outlets->count() === 1 ? $outlets->first() : null;
    }

    public function printLineLabels(int $index): void
    {
        Gate::authorize('purchase_invoices.print_labels');
        $line = $this->lineItems[$index] ?? null;
        $productId = (int) ($line['product_id'] ?? 0);
        $quantity = filter_var($line['quantity'] ?? null, FILTER_VALIDATE_INT);
        $outlet = $this->labelOutlet();
        $price = $productId > 0 ? $this->contextualSalePrice($productId, (string) ($line['base_consumer_price'] ?? '0')) : null;
        if ($productId <= 0 || $quantity === false || $quantity < 1 || $quantity > 500 || $outlet === null || $price === null) {
            $this->dispatch('purchase-line-label-error');
            $this->addError('lineItems.'.$index.'.labels', __('Select a product, a quantity from 1 to 500, and a branch with one priced selling outlet.'));

            return;
        }
        $product = Product::query()->with(['barcodes' => fn ($query) => $query->active()->orderByDesc('is_primary')])->find($productId);
        $barcode = $product?->barcodes->first();
        if ($barcode === null) {
            $this->dispatch('purchase-line-label-error');
            $this->addError('lineItems.'.$index.'.labels', __('Only a real active product barcode can be printed.'));

            return;
        }
        session(['barcode_label_preview' => [
            'store_id' => $outlet->id,
            'rows' => [['product_id' => $productId, 'barcode_id' => $barcode->id, 'copies' => $quantity]],
            'prices' => [$productId => $price],
        ]]);
        $this->dispatch('purchase-line-label-ready', url: route('pricing.labels.preview.show'));
    }

    public function openEditModal(int $id): void
    {
        Gate::authorize('purchase_invoices_supplier_returns.edit');
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);
        $visibleStoreIds = Store::query()->visibleTo($actor)->select('id');
        $invoice = PurchaseInvoice::query()
            ->whereIn('store_id', $visibleStoreIds)
            ->with(['lines', 'charges'])
            ->findOrFail($id);
        abort_if($invoice->status !== 'draft', 422, __('Only draft purchase invoices can be edited.'));
        $this->invoiceCharges = $invoice->charges->map(fn ($charge): array => ['charge_type' => (string) $charge->charge_type, 'amount' => rtrim(rtrim((string) $charge->amount, '0'), '.'), 'accounting_treatment' => (string) $charge->accounting_treatment, 'notes' => (string) $charge->notes])->all();

        $this->resetValidation();
        $this->editingInvoiceId = $invoice->id;
        $this->amendingInvoiceId = null;
        $this->amendingInvoiceNumber = '';
        $this->amendReason = '';
        $this->amendPaymentLocked = false;
        $this->amendLockedPaymentSummary = null;
        $this->formToken = '';
        $this->payNowAmount = '';
        $this->payNowMethodId = '';
        $this->payNowCashAccountId = '';
        $this->invoiceForm = [
            'supplier_id' => (string) $invoice->supplier_id,
            'store_id' => (string) $invoice->store_id,
            'purchase_order_id' => $invoice->purchase_order_id ? (string) $invoice->purchase_order_id : '',
            'supplier_reference' => $invoice->supplier_reference ?: '',
            'invoice_date' => $invoice->invoice_date?->format('Y-m-d') ?: now()->toDateString(),
            'currency_code' => $invoice->currency_code ?: '',
            'notes' => $invoice->notes ?: '',
            'lock_version' => $invoice->lock_version,
        ];
        $this->lineItems = $invoice->lines->map(fn ($line): array => [
            'product_id' => (string) $line->product_id,
            'product_unit_id' => $line->product_unit_id ? (string) $line->product_unit_id : '',
            'purchase_order_line_id' => $line->purchase_order_line_id ? (string) $line->purchase_order_line_id : '',
            'quantity' => (string) ($line->entered_quantity ?? $line->quantity),
            'unit_cost' => (string) ($line->entered_unit_price ?? $line->unit_cost),
            'base_consumer_price' => (string) ($line->base_consumer_price ?? $line->product?->sale_price ?? 0),
            'discount_type' => $line->discount_type ?: '',
            'discount_value' => (string) $line->discount_value,
            'bonus_quantity' => \App\Support\ProductQuantity::format(bcdiv((string) ($line->bonus_quantity ?? '0'), (string) (($line->conversion_factor_snapshot ?? 0) > 0 ? $line->conversion_factor_snapshot : '1'), 6)),
            'price_source' => 'saved_draft_cost',
            'price_date' => '',
            'price_currency' => $invoice->currency_code ?: '',
        ])->all();
        $this->lineItems = $this->lineItems ?: [$this->emptyLine()];
        $this->confirmedSupplierId = (string) $invoice->supplier_id;
        $this->supplierProductsOnly = false;
        $this->showFormModal = true;
    }

    public function openAmendModal(int $id): void
    {
        Gate::authorize('purchase_invoices.reverse');
        Gate::authorize('purchase_invoices.draft');
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);
        $visibleStoreIds = Store::query()->visibleTo($actor)->select('id');
        $invoice = PurchaseInvoice::query()
            ->whereIn('store_id', $visibleStoreIds)
            ->with(['lines.product', 'supplier', 'store', 'charges'])
            ->findOrFail($id);
        abort_if($invoice->status !== 'approved', 422, __('Only approved invoices can be amended.'));
        $this->invoiceCharges = $invoice->charges->map(fn ($charge): array => ['charge_type' => (string) $charge->charge_type, 'amount' => rtrim(rtrim((string) $charge->amount, '0'), '.'), 'accounting_treatment' => (string) $charge->accounting_treatment, 'notes' => (string) $charge->notes])->all();

        $this->resetValidation();
        $this->editingInvoiceId = null;
        $this->amendingInvoiceId = $invoice->id;
        $this->amendingInvoiceNumber = $invoice->invoice_number ?: ('#'.$invoice->id);
        $this->amendReason = '';
        $this->formToken = '';
        $this->invoiceForm = [
            'supplier_id' => (string) $invoice->supplier_id,
            'store_id' => (string) $invoice->store_id,
            'purchase_order_id' => $invoice->purchase_order_id ? (string) $invoice->purchase_order_id : '',
            'supplier_reference' => $invoice->supplier_reference ?: '',
            'invoice_date' => $invoice->invoice_date?->format('Y-m-d') ?: now()->toDateString(),
            'currency_code' => $invoice->currency_code ?: 'EGP',
            'notes' => $invoice->notes ?: '',
            'lock_version' => $invoice->lock_version,
        ];
        $this->lineItems = $invoice->lines->map(function ($line) use ($invoice): array {
            $factor = (float) ($line->conversion_factor_snapshot ?? 1) > 0 ? (string) $line->conversion_factor_snapshot : '1';

            return [
                'product_id' => (string) $line->product_id,
                'product_unit_id' => $line->product_unit_id ? (string) $line->product_unit_id : '',
                'purchase_order_line_id' => $line->purchase_order_line_id ? (string) $line->purchase_order_line_id : '',
                'quantity' => \App\Support\ProductQuantity::format($line->entered_quantity ?? $line->paidQuantity()),
                'unit_cost' => (string) ($line->entered_unit_price ?? $line->unit_cost),
                'base_consumer_price' => (string) ($line->base_consumer_price ?? $line->product?->sale_price ?? 0),
                'discount_type' => $line->discount_type ?: '',
                'discount_value' => (string) $line->discount_value,
                'bonus_quantity' => \App\Support\ProductQuantity::format(bcdiv((string) ($line->bonus_quantity ?? '0'), $factor, 6)),
                'price_source' => 'saved_draft_cost',
                'price_date' => '',
                'price_currency' => $invoice->currency_code ?: 'EGP',
            ];
        })->all();
        $this->lineItems = $this->lineItems ?: [$this->emptyLine()];

        $linked = SupplierPayment::findActiveForPurchaseInvoice($invoice->id);
        $this->amendPaymentLocked = false;
        $this->amendLockedPaymentSummary = null;
        if ($linked !== null) {
            $linked->loadMissing(['paymentMethod', 'shift', 'cashAccount']);
            $isAr = str_starts_with(app()->getLocale(), 'ar');
            $methodLabel = $linked->paymentMethod ? ($isAr ? $linked->paymentMethod->name_ar : ($linked->paymentMethod->name_en ?: $linked->paymentMethod->name_ar)) : '—';
            if ($linked->shift_id !== null && $linked->shift?->status !== ShiftState::Open) {
                $this->amendPaymentLocked = true;
                $this->amendLockedPaymentSummary = $isAr
                    ? sprintf('يوجد دفع فوري مسجّل بمبلغ %s %s (%s) على وردية مغلقة (#%d) — سيبقى محفوظًا كما هو حفاظًا على جرد الوردية، ويمكنك تعديل الأصناف والأسعار هنا.', number_format((float) $linked->amount, 2), $linked->currency_code, $methodLabel, $linked->shift_id)
                    : sprintf('Linked payment of %s %s (%s) is on closed shift #%d and will stay untouched. You can amend items and prices here.', number_format((float) $linked->amount, 2), $linked->currency_code, $methodLabel, $linked->shift_id);
                $this->payNowAmount = '';
                $this->payNowMethodId = '';
                $this->payNowCashAccountId = '';
            } else {
                $this->payNowAmount = number_format((float) $linked->amount, 2, '.', '');
                $this->payNowMethodId = (string) $linked->payment_method_id;
                $this->payNowCashAccountId = $linked->cash_account_id ? (string) $linked->cash_account_id : '';
            }
        } else {
            $this->payNowAmount = '';
            $this->payNowMethodId = '';
            $this->payNowCashAccountId = '';
        }

        $this->confirmedSupplierId = (string) $invoice->supplier_id;
        $this->supplierProductsOnly = false;
        $this->showFormModal = true;
    }

    public function openPaymentAdjustModal(int $id): void
    {
        Gate::authorize('purchase_invoices.approve');
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);
        $visibleStoreIds = Store::query()->visibleTo($actor)->select('id');
        $invoice = PurchaseInvoice::query()
            ->whereIn('store_id', $visibleStoreIds)
            ->with(['supplier', 'store'])
            ->findOrFail($id);
        abort_if($invoice->status !== 'approved', 422, __('Only approved invoices can have their cash payment adjusted.'));

        $this->resetValidation();
        $this->paymentAdjustInvoiceId = $invoice->id;
        $this->paymentAdjustInvoiceNumber = $invoice->invoice_number ?: ('#'.$invoice->id);
        $this->paymentAdjustInvoiceTotal = number_format((float) $invoice->total_amount, 2, '.', '');
        $this->paymentAdjustCurrency = strtoupper((string) ($invoice->currency_code ?: 'EGP'));
        $this->paymentAdjustReason = '';
        $this->paymentAdjustLocked = false;
        $this->paymentAdjustCurrentSummary = null;

        $linked = SupplierPayment::findActiveForPurchaseInvoice($invoice->id);
        if ($linked !== null) {
            $linked->loadMissing(['paymentMethod', 'shift', 'cashAccount']);
            $isAr = str_starts_with(app()->getLocale(), 'ar');
            $methodLabel = $linked->paymentMethod ? ($isAr ? $linked->paymentMethod->name_ar : ($linked->paymentMethod->name_en ?: $linked->paymentMethod->name_ar)) : '—';
            $channel = $linked->shift_id !== null
                ? ($isAr ? 'وردية #'.$linked->shift_id : 'Shift #'.$linked->shift_id)
                : ($linked->cashAccount ? ($isAr ? $linked->cashAccount->name_ar : ($linked->cashAccount->name_en ?: $linked->cashAccount->name_ar)) : '—');
            $this->paymentAdjustCurrentSummary = sprintf('%s %s · %s · %s', number_format((float) $linked->amount, 2), $linked->currency_code, $methodLabel, $channel);
            $this->paymentAdjustAmount = number_format((float) $linked->amount, 2, '.', '');
            $this->paymentAdjustMethodId = (string) $linked->payment_method_id;
            $this->paymentAdjustCashAccountId = $linked->cash_account_id ? (string) $linked->cash_account_id : '';
            if ($linked->shift_id !== null && $linked->shift?->status !== ShiftState::Open) {
                $this->paymentAdjustLocked = true;
            }
        } else {
            $this->paymentAdjustAmount = '';
            $this->paymentAdjustMethodId = '';
            $this->paymentAdjustCashAccountId = '';
        }

        $this->showPaymentAdjustModal = true;
    }

    public function savePaymentAdjustment(AdjustPurchaseInvoicePaymentAction $action): void
    {
        Gate::authorize('purchase_invoices.approve');
        $this->resetValidation();
        $isAr = str_starts_with(app()->getLocale(), 'ar');

        $rules = [
            'paymentAdjustReason' => 'required|string|min:3|max:500',
        ];
        $hasAmount = trim($this->paymentAdjustAmount) !== '' && bccomp((string) (is_numeric($this->paymentAdjustAmount) ? $this->paymentAdjustAmount : '0'), '0', 2) > 0;
        if (trim($this->paymentAdjustAmount) !== '') {
            $rules['paymentAdjustAmount'] = 'numeric|gte:0';
        }
        if ($hasAmount) {
            $selectedAdjustMethod = \App\Modules\Platform\Models\PaymentMethod::query()->where('status', 'active')->find((int) $this->paymentAdjustMethodId);
            $adjustRequiredType = PaymentMethodSemantics::requiredCashAccountType($selectedAdjustMethod?->type);
            $rules['paymentAdjustMethodId'] = 'required|integer|exists:payment_methods,id';
            $rules['paymentAdjustCashAccountId'] = $adjustRequiredType !== null ? 'required|integer|exists:cash_accounts,id' : 'nullable|integer|exists:cash_accounts,id';
        }
        $this->validate($rules, attributes: [
            'paymentAdjustReason' => $isAr ? 'سبب التعديل' : 'Reason',
            'paymentAdjustAmount' => $isAr ? 'المبلغ النقدي الجديد' : 'New cash amount',
            'paymentAdjustMethodId' => $isAr ? 'طريقة الدفع' : 'Payment method',
            'paymentAdjustCashAccountId' => match (isset($adjustRequiredType) ? $adjustRequiredType : null) {
                'bank' => $isAr ? 'الحساب البنكي' : 'Bank account',
                'wallet' => $isAr ? 'المحفظة الإلكترونية' : 'Electronic wallet',
                default => $isAr ? 'الخزينة النقدية' : 'Cash account',
            },
        ]);

        try {
            $result = $action->execute(
                (int) $this->paymentAdjustInvoiceId,
                $this->paymentAdjustReason,
                $hasAmount ? [
                    'amount' => bcadd($this->paymentAdjustAmount, '0', 2),
                    'method_id' => (int) $this->paymentAdjustMethodId,
                    'cash_account_id' => $this->paymentAdjustCashAccountId !== '' ? (int) $this->paymentAdjustCashAccountId : null,
                ] : null,
            );
            $this->showPaymentAdjustModal = false;
            $this->paymentAdjustInvoiceId = null;
            $msg = $result['new_payment'] !== null
                ? __('Invoice cash payment updated successfully.')
                : __('Linked invoice cash payment removed and reversed.');
            Flux::toast($msg, variant: 'success');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            throw $exception;
        } catch (\InvalidArgumentException $exception) {
            $this->addError('paymentAdjustError', $exception->getMessage());
            Flux::toast($exception->getMessage(), variant: 'danger');
        } catch (Throwable $exception) {
            $this->addError('paymentAdjustError', \App\Support\UserSafeError::message($exception));
            Flux::toast(\App\Support\UserSafeError::message($exception), variant: 'danger');
        }
    }

    public function updatedInvoiceFormSupplierId($supplierId): void
    {
        $supplierId = filled($supplierId) ? (string) $supplierId : '';
        if ($this->confirmedSupplierId !== '' && $supplierId !== $this->confirmedSupplierId && collect($this->lineItems)->contains(fn (array $line): bool => filled($line['product_id'] ?? null))) {
            $this->pendingSupplierId = $supplierId;
            $this->invoiceForm['supplier_id'] = $this->confirmedSupplierId;
            $this->showSupplierChangeConfirmation = true;

            return;
        }
        $this->confirmedSupplierId = $supplierId;
        $this->dispatch('purchasing-product-focus');
    }

    public function confirmSupplierChange(SupplierProductPrice $prices): void
    {
        Gate::authorize('purchase_invoices.draft');
        $this->invoiceForm['supplier_id'] = $this->pendingSupplierId;
        $this->confirmedSupplierId = $this->pendingSupplierId;
        $this->pendingSupplierId = '';
        $this->invoiceForm['purchase_order_id'] = '';
        $store = filled($this->invoiceForm['store_id'])
            ? Store::query()->visibleTo(auth()->user())->find((int) $this->invoiceForm['store_id'])
            : null;
        $productIds = collect($this->lineItems)->pluck('product_id')->filter()->map(fn ($id): int => (int) $id)->unique()->all();
        $productsById = $productIds === [] ? collect() : Product::query()->sellable()->with('productUnits.unit')->whereIn('id', $productIds)->get()->keyBy('id');
        foreach ($this->lineItems as &$line) {
            $line['purchase_order_line_id'] = '';
            if (! filled($line['product_id'] ?? null) || ($line['price_source'] ?? '') === 'manual_authorized_cost') {
                continue;
            }
            $product = $productsById->get((int) $line['product_id']);
            if ($product === null || $store === null || blank($this->confirmedSupplierId)) {
                continue;
            }
            $price = $prices->resolve($product, (int) $this->confirmedSupplierId, (int) $store->company_id, $this->invoiceForm['currency_code'] ?: null);
            $unit = filled($line['product_unit_id'] ?? null) ? $product->productUnits->firstWhere('id', (int) $line['product_unit_id']) : null;
            $factor = (string) ($unit?->conversion_factor ?? '1');
            if (bccomp($factor, '0', 6) <= 0) {
                $factor = '1';
            }
            $line['unit_cost'] = $price['unit_cost'] === null ? '' : bcmul((string) $price['unit_cost'], $factor, 4);
            $line['price_source'] = $price['price_source'];
            $line['price_date'] = $price['price_date'] ?? '';
            $line['price_currency'] = $price['price_currency'] ?? '';
        }
        unset($line);
        $this->showSupplierChangeConfirmation = false;
        $this->dispatch('purchasing-product-focus');
    }

    public function cancelSupplierChange(): void
    {
        $this->pendingSupplierId = '';
        $this->showSupplierChangeConfirmation = false;
    }

    public function addLine(): void
    {
        if (! filled($this->invoiceForm['supplier_id'])) {
            Flux::toast(__('Select a supplier before adding products.'), variant: 'warning');

            return;
        }
        foreach ($this->lineItems as $index => $line) {
            if (blank($line['product_id'] ?? null)) {
                $this->dispatch('invoice-line-search-focus', index: $index);

                return;
            }
        }

        $this->lineItems[] = $this->emptyLine();
    }

    public function selectInvoiceProduct(int $index, int $productId, SupplierProductPrice $prices): void
    {
        Gate::authorize('purchase_invoices.draft');
        abort_unless(filled($this->invoiceForm['supplier_id']), 422, __('Select a supplier before adding products.'));
        abort_unless(array_key_exists($index, $this->lineItems), 422);
        $store = Store::query()->visibleTo(auth()->user())->findOrFail((int) $this->invoiceForm['store_id']);
        $product = Product::query()->sellable()->availableToCompany((int) $store->company_id)->with('productUnits.unit')->findOrFail($productId);
        $price = $prices->resolve($product, (int) $this->invoiceForm['supplier_id'], (int) $store->company_id, $this->invoiceForm['currency_code'] ?: null);
        $this->insertProduct($product, $price, $index);
    }

    public function addItemEntry(SupplierProductPrice $prices): void
    {
        Gate::authorize('purchase_invoices.draft');
        if (! filled($this->invoiceForm['supplier_id'])) { Flux::toast(__('Select a supplier before adding products.'), variant: 'warning'); return; }
        $store = Store::query()->visibleTo(auth()->user())->findOrFail((int) $this->invoiceForm['store_id']);
        $lookup = trim($this->itemEntry);
        if ($lookup === '') { $this->dispatch('invoice-scanner-focus'); return; }
        $product = Product::query()->sellable()
            ->availableToCompany((int) $store->company_id)
            ->when($this->supplierProductsOnly, fn ($query) => $query->whereHas('productSuppliers', fn ($relations) => $relations->where('supplier_id', (int) $this->invoiceForm['supplier_id'])))
            ->where(function ($query) use ($lookup): void {
            $query->where('item_code', $lookup)->orWhereHas('barcodes', fn ($barcodes) => $barcodes->where('barcode', $lookup)->where('status', 'active'));
        })->first();
        if (! $product) { $this->openQuickProduct($lookup); return; }
        $this->insertProduct($product, $prices->resolve($product, (int) $this->invoiceForm['supplier_id'], (int) $store->company_id, $this->invoiceForm['currency_code'] ?: null));
    }

    public function selectSearchProduct(int $productId, SupplierProductPrice $prices): void
    {
        Gate::authorize('purchase_invoices.draft');
        abort_unless(filled($this->invoiceForm['supplier_id']), 422, __('Select a supplier before adding products.'));
        $store = Store::query()->visibleTo(auth()->user())->findOrFail((int) $this->invoiceForm['store_id']);
        $product = Product::query()->sellable()->availableToCompany((int) $store->company_id)->with('productUnits.unit')->findOrFail($productId);
        $price = $prices->resolve($product, (int) $this->invoiceForm['supplier_id'], (int) $store->company_id, $this->invoiceForm['currency_code'] ?: null);
        $this->insertProduct($product, $price);
        $this->productSearch = '';
    }

    public function updatedProductSearch(): void
    {
        $this->productSearchRequest++;
    }

    public function searchProductsNow(string $term): void
    {
        $this->productSearch = trim($term);
        $this->productSearchRequest++;
    }

    public function openQuickProduct(string $barcode = '', ?int $lineIndex = null): void
    {
        Gate::authorize('products_categories_brands.create');
        if (! filled($this->invoiceForm['supplier_id'])) {
            Flux::toast(__('Select a supplier before adding products.'), variant: 'warning');

            return;
        }
        $this->resetValidation();
        $this->quickProductLineIndex = $lineIndex;
        $this->quickProduct = [
            'barcode_registration_type' => 'international',
            'barcode' => trim($barcode !== '' ? $barcode : $this->itemEntry),
            'model_number' => '',
            'name_ar' => '',
            'name_en' => '',
            'category_id' => '',
            'brand_id' => '',
            'preferred_supplier_id' => (string) ($this->invoiceForm['supplier_id'] ?: ''),
            'product_type' => 'standard',
            'status' => 'active',
            'average_cost' => '',
            'sale_price' => '',
            'open_price' => false,
        ];
        $this->showQuickProduct = true;
    }

    public function closeQuickProduct(): void
    {
        $this->showQuickProduct = false;
        $this->dispatch('invoice-line-search-focus', index: $this->quickProductLineIndex);
        $this->quickProductLineIndex = null;
    }

    public function quickProductLocalPreview(): ?string
    {
        $supplierId = filled($this->invoiceForm['supplier_id']) ? (int) $this->invoiceForm['supplier_id'] : null;
        try {
            return app(ReserveProductIdentityAction::class)->preview($supplierId);
        } catch (Throwable) {
            return null;
        }
    }

    public function quickProductLocalPreviewError(): ?string
    {
        $supplierId = filled($this->invoiceForm['supplier_id']) ? (int) $this->invoiceForm['supplier_id'] : null;
        if ($supplierId === null) {
            return __('Select a supplier before adding products.');
        }

        try {
            app(ReserveProductIdentityAction::class)->preview($supplierId);

            return null;
        } catch (\InvalidArgumentException $exception) {
            return $exception->getMessage();
        } catch (Throwable $exception) {
            return \App\Support\UserSafeError::message($exception);
        }
    }

    /** @param array{unit_cost: string|null, price_source: string, price_date: string|null, price_currency: string|null}|null $price */
    private function insertProduct(Product $product, ?array $price = null, ?int $targetIndex = null): void
    {
        foreach ($this->lineItems as $index => $line) {
            if ($index !== $targetIndex && (int) ($line['product_id'] ?? 0) === $product->id) {
                $this->lineItems[$index]['quantity'] = bcadd((string) $line['quantity'], '1', 6);
                if ($targetIndex !== null && blank($this->lineItems[$targetIndex]['product_id'] ?? null) && count($this->lineItems) > 1) {
                    array_splice($this->lineItems, $targetIndex, 1);
                    $index -= $targetIndex < $index ? 1 : 0;
                }
                $this->itemEntry='';
                $this->dispatch('invoice-line-focus', index: $index);
                return;
            }
        }
        $store = Store::query()->visibleTo(auth()->user())->findOrFail((int) $this->invoiceForm['store_id']);
        $price ??= app(SupplierProductPrice::class)->resolve($product, (int) $this->invoiceForm['supplier_id'], (int) $store->company_id, $this->invoiceForm['currency_code'] ?: null);
        $product->loadMissing('productUnits.unit');
        $purchaseUnit = $product->productUnits->firstWhere('is_purchase_unit', true) ?? $product->productUnits->firstWhere('is_base_unit', true);
        $factor = (string) ($purchaseUnit?->conversion_factor ?? '1');
        if (bccomp($factor, '0', 6) <= 0) {
            $factor = '1';
        }
        $unitCost = $price['unit_cost'] === null ? '' : bcmul((string) $price['unit_cost'], $factor, 4);
        $productLine = [...$this->emptyLine(), 'product_id'=>(string)$product->id, 'product_unit_id'=>$purchaseUnit ? (string)$purchaseUnit->id : '', 'unit_cost'=>$unitCost, 'base_consumer_price'=>(string)($product->sale_price ?? 0), 'price_source'=>$price['price_source'], 'price_date'=>$price['price_date'] ?? '', 'price_currency'=>$price['price_currency'] ?? ''];
        if ($targetIndex !== null && array_key_exists($targetIndex, $this->lineItems)) {
            $this->lineItems[$targetIndex] = [...$this->lineItems[$targetIndex], ...$productLine];
        } else {
            if (count($this->lineItems) === 1 && empty($this->lineItems[0]['product_id'])) $this->lineItems=[];
            $this->lineItems[] = $productLine;
            $targetIndex = array_key_last($this->lineItems);
        }
        $this->itemEntry='';
        $this->dispatch('invoice-line-focus', index: $targetIndex);
    }

    public function createQuickProduct(SaveProductAction $save, AddBarcodeAction $barcodes): void
    {
        Gate::authorize('purchase_invoices.draft');
        Gate::authorize('products_categories_brands.create');

        try {
            $validated = $this->validate([
                'quickProduct.barcode_registration_type' => ['required', Rule::in(['international', 'local'])],
                'quickProduct.barcode' => [Rule::requiredIf(fn (): bool => $this->quickProduct['barcode_registration_type'] === 'international'), 'nullable', 'string', 'max:64', 'regex:/^\S+$/', Rule::unique('products', 'item_code'), Rule::unique('barcodes', 'barcode')],
                'quickProduct.model_number' => ['nullable', 'string', 'max:100'],
                'quickProduct.name_ar' => ['required', 'string', 'max:255'],
                'quickProduct.name_en' => ['nullable', 'string', 'max:255'],
                'quickProduct.category_id' => ['required', 'integer', Rule::exists('categories', 'id')->where('status', 'active')],
                'quickProduct.brand_id' => ['nullable', 'integer', Rule::exists('brands', 'id')->where('status', 'active')],
                'quickProduct.preferred_supplier_id' => [Rule::requiredIf(fn (): bool => $this->quickProduct['barcode_registration_type'] === 'local'), 'nullable', 'integer', Rule::exists('suppliers', 'id')->where('status', 'active')],
                'quickProduct.product_type' => ['required', Rule::in(['standard', 'composite', 'service'])],
                'quickProduct.status' => ['required', Rule::in(['active', 'inactive'])],
                'quickProduct.average_cost' => [Rule::excludeIf(! Gate::allows('products_categories_brands.cost_view')), ...app(ProductPricingContract::class)->costRules()],
                'quickProduct.sale_price' => ['required', 'numeric', 'min:0.01'],
                'quickProduct.open_price' => ['required', 'boolean'],
            ], [], [
                'quickProduct.barcode_registration_type' => __('Barcode registration type'),
                'quickProduct.barcode' => __('Barcode / SKU'),
                'quickProduct.model_number' => __('Model number'),
                'quickProduct.name_ar' => __('Arabic product name'),
                'quickProduct.name_en' => __('English product name'),
                'quickProduct.category_id' => __('Category / subcategory'),
                'quickProduct.brand_id' => __('Brand'),
                'quickProduct.preferred_supplier_id' => __('Supplier'),
                'quickProduct.product_type' => __('Product type'),
                'quickProduct.status' => __('Status'),
                'quickProduct.average_cost' => __('Cost price'),
                'quickProduct.sale_price' => __('Base consumer selling price'),
                'quickProduct.open_price' => __('Open-price product'),
            ])['quickProduct'];

            $validated['preferred_supplier_id'] = (int) $this->invoiceForm['supplier_id'];
            $supplier = Supplier::query()->whereKey($validated['preferred_supplier_id'])->where('status', 'active')->firstOrFail();
            if ($validated['barcode_registration_type'] === 'local') {
                try {
                    app(ReserveProductIdentityAction::class)->preview($supplier->id);
                } catch (\InvalidArgumentException $exception) {
                    throw ValidationException::withMessages(['quickProduct.preferred_supplier_id' => $exception->getMessage()]);
                }
            }

            $lookup = trim((string) $validated['barcode']);
            $isInternationalBarcode = $validated['barcode_registration_type'] === 'international';
            if ($isInternationalBarcode) {
                app(\App\Modules\Catalog\Support\ProductBarcodePolicy::class)->international($lookup);
            }

            $product = DB::transaction(function () use ($save, $barcodes, $validated, $lookup, $isInternationalBarcode): Product {
                $product = $save->execute([
                    ...$validated,
                    'item_code' => '',
                    'preferred_supplier_id' => $validated['preferred_supplier_id'] ?: null,
                ]);

                if ($isInternationalBarcode) {
                    $barcodes->addSupplierBarcode($product->id, $lookup);
                }

                return $product->fresh();
            });

            $this->showQuickProduct = false;
            $targetIndex = $this->quickProductLineIndex;
            $this->quickProductLineIndex = null;
            $store = Store::query()->visibleTo(auth()->user())->findOrFail((int) $this->invoiceForm['store_id']);
            $price = app(SupplierProductPrice::class)->resolve($product, (int) $this->invoiceForm['supplier_id'], (int) $store->company_id, $this->invoiceForm['currency_code'] ?: null);
            $this->insertProduct($product, $price, $targetIndex);
            Flux::toast(__('Product card created and added to the draft invoice.'), variant: 'success');
        } catch (ValidationException $exception) {
            $this->setErrorBag($exception->validator->errors());
        } catch (Throwable $exception) {
            $this->addError('quickProduct.barcode', \App\Support\UserSafeError::message($exception));
        }
    }

    public function addCharge(): void
    {
        $this->invoiceCharges[] = ['charge_type' => 'loading', 'amount' => '', 'accounting_treatment' => 'landed_cost', 'notes' => ''];
    }

    public function removeCharge(int $index): void
    {
        unset($this->invoiceCharges[$index]);
        $this->invoiceCharges = array_values($this->invoiceCharges);
    }

    /** @return array<int, array<string, string>> */
    private function submittedCharges(): array
    {
        return collect($this->invoiceCharges)
            ->filter(fn (array $charge): bool => trim((string) ($charge['amount'] ?? '')) !== '')
            ->values()->all();
    }

    public function removeLine(int $index): void
    {
        if (count($this->lineItems) > 1) {
            array_splice($this->lineItems, $index, 1);
        }
    }

    public function saveInvoice(SaveAndPostPurchaseInvoiceAction $action): void
    {
        Gate::authorize('purchase_invoices.draft');
        $this->resetErrorBag('approval');
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);
        $visibleStoreIds = Store::query()->visibleTo($actor)->select('id');
        $isAmending = $this->amendingInvoiceId !== null;
        if ($isAmending) {
            Gate::authorize('purchase_invoices.reverse');
            $original = PurchaseInvoice::query()->whereIn('store_id', $visibleStoreIds)->findOrFail($this->amendingInvoiceId);
            $this->invoiceForm['store_id'] = (string) $original->store_id;
            $this->invoiceForm['purchase_order_id'] = (string) ($original->purchase_order_id ?? '');
            $this->updatedInvoiceFormStoreId();
        } elseif ($this->editingInvoiceId !== null) {
            $draft = PurchaseInvoice::query()->whereIn('store_id', $visibleStoreIds)->findOrFail($this->editingInvoiceId);
            $this->invoiceForm['store_id'] = (string) $draft->store_id;
            $this->invoiceForm['purchase_order_id'] = (string) ($draft->purchase_order_id ?? '');
        } else {
            $this->invoiceForm['purchase_order_id'] = '';
            $warehouse = app(DefaultOperatingContext::class)->requireConfiguredWarehouse($actor, 'invoiceForm.store_id');
            if ((string) $warehouse->id !== $this->invoiceForm['store_id']) {
                $this->invoiceForm['store_id'] = (string) $warehouse->id;
                $this->updatedInvoiceFormStoreId();
                throw \Illuminate\Validation\ValidationException::withMessages(['invoiceForm.store_id' => __('The default warehouse changed. Review the form and submit it again.')]);
            }
            $this->updatedInvoiceFormStoreId();
        }
        $payNow = trim($this->payNowAmount) !== '' && bccomp((string) (is_numeric($this->payNowAmount) ? $this->payNowAmount : '0'), '0', 2) > 0 && Gate::allows('purchase_invoices.approve');
        if ($isAmending) {
            $this->validate([
                'amendReason' => 'required|string|min:3|max:500',
            ], attributes: [
                'amendReason' => str_starts_with(app()->getLocale(), 'ar') ? 'سبب التعديل' : 'Amendment reason',
            ]);
        }
        if ($payNow) {
            $selectedPayNowMethod = \App\Modules\Platform\Models\PaymentMethod::query()->where('status', 'active')->find((int) $this->payNowMethodId);
            $payNowRequiredType = PaymentMethodSemantics::requiredCashAccountType($selectedPayNowMethod?->type);
            $isAr = str_starts_with(app()->getLocale(), 'ar');
            $this->validate([
                'payNowAmount' => 'required|decimal:0,2|gt:0',
                'payNowMethodId' => 'required|integer|exists:payment_methods,id',
                'payNowCashAccountId' => $payNowRequiredType !== null ? 'required|integer|exists:cash_accounts,id' : 'nullable|integer|exists:cash_accounts,id',
            ], attributes: [
                'payNowCashAccountId' => match ($payNowRequiredType) {
                    'bank' => $isAr ? 'الحساب البنكي' : 'Bank account',
                    'wallet' => $isAr ? 'المحفظة الإلكترونية' : 'Electronic wallet',
                    default => $isAr ? 'الخزينة النقدية' : 'Cash account',
                },
            ]);
        }
        $this->validate([
            'invoiceForm.supplier_id' => 'required|exists:suppliers,id',
            'invoiceForm.store_id' => 'required|exists:stores,id',
            'invoiceForm.purchase_order_id' => 'nullable|exists:purchase_orders,id',
            'invoiceForm.supplier_reference' => 'nullable|string|max:100',
            'invoiceForm.invoice_date' => 'required|date',
            'invoiceForm.currency_code' => 'nullable|string|size:3',
            'invoiceForm.notes' => 'nullable|string|max:5000',
            'lineItems' => 'required|array|min:1',
            'lineItems.*.product_id' => 'required|exists:products,id',
            'lineItems.*.product_unit_id' => 'nullable|exists:product_units,id',
            'lineItems.*.quantity' => 'required|decimal:0,6|gt:0',
            'lineItems.*.unit_cost' => 'required|numeric|gte:0',
            'lineItems.*.base_consumer_price' => 'required|numeric|gte:0',
            'lineItems.*.discount_type' => 'nullable|in:percentage,amount',
            'lineItems.*.discount_value' => 'nullable|numeric|gte:0',
            'lineItems.*.bonus_quantity' => 'nullable|decimal:0,6|gte:0',
            'invoiceCharges.*.charge_type' => ['required', Rule::in(\App\Modules\Purchasing\Actions\SavePurchaseInvoiceChargesAction::TYPES)],
            'invoiceCharges.*.amount' => 'nullable|numeric',
            'invoiceCharges.*.accounting_treatment' => 'required|in:landed_cost,period_expense',
            'invoiceCharges.*.notes' => 'nullable|string|max:255',
        ]);

        try {
            $payNowPayload = $payNow ? ['amount' => bcadd($this->payNowAmount, '0', 2), 'method_id' => (int) $this->payNowMethodId, 'cash_account_id' => $this->payNowCashAccountId !== '' ? (int) $this->payNowCashAccountId : null] : null;
            if ($isAmending) {
                $invoice = app(AmendPurchaseInvoiceAction::class)->execute(
                    originalInvoiceId: (int) $this->amendingInvoiceId,
                    expectedVersion: (int) $this->invoiceForm['lock_version'],
                    reason: $this->amendReason,
                    data: [...$this->invoiceForm, 'charges' => $this->submittedCharges()],
                    lines: $this->lineItems,
                    payNow: $payNowPayload,
                    keepClosedShiftPayment: $this->amendPaymentLocked,
                );
                $this->amendingInvoiceId = null;
                $this->amendingInvoiceNumber = '';
                $this->amendReason = '';
                $this->amendPaymentLocked = false;
                $this->amendLockedPaymentSummary = null;
                $this->showFormModal = false;
                $this->payNowAmount = '';
                $this->formToken = '';
                Flux::toast(__('Purchase invoice amended and posted successfully.'), variant: 'success');
                $this->editingInvoiceId = $invoice->id;
            } else {
                $invoice = $action->execute(
                    data: [...$this->invoiceForm, 'charges' => $this->submittedCharges()],
                    lines: $this->lineItems,
                    id: $this->editingInvoiceId,
                    expectedVersion: $this->editingInvoiceId ? (int) $this->invoiceForm['lock_version'] : null,
                    formToken: $this->editingInvoiceId ? null : $this->formToken,
                    payNow: $payNowPayload,
                );
                $this->showFormModal = false;
                $this->payNowAmount = '';
                $this->formToken = '';
                Flux::toast($payNow ? __('Purchase invoice posted and the supplier payment recorded.') : __('Purchase invoice saved and posted to stock.'), variant: 'success');
                $this->editingInvoiceId = $invoice->id;
            }
        } catch (\Illuminate\Validation\ValidationException $exception) {
            throw $exception;
        } catch (\InvalidArgumentException $exception) {
            $this->addError('approval', $exception->getMessage());
            Flux::toast($exception->getMessage(), variant: 'danger');
        } catch (Throwable $exception) {
            Flux::toast(\App\Support\UserSafeError::message($exception), variant: 'danger');
        }
    }

    /** Post an older invoice that was saved or submitted before direct posting existed. */
    public function postInvoice(int $id, ApprovePurchaseInvoiceAction $action): void
    {
        Gate::authorize('purchase_invoices.draft');
        try {
            $invoice = PurchaseInvoice::query()->whereIn('store_id', Store::query()->visibleTo(Auth::user())->select('id'))->findOrFail($id);
            $action->execute($invoice->id, $invoice->lock_version, directPost: true);
            Flux::toast(__('Purchase invoice saved and posted to stock.'), variant: 'success');
        } catch (\InvalidArgumentException $exception) {
            Flux::toast($exception->getMessage(), variant: 'danger');
        } catch (Throwable $exception) {
            Flux::toast(\App\Support\UserSafeError::message($exception), variant: 'danger');
        }
    }

    public function openDistribution(int $id): void
    {
        Gate::authorize('purchase_invoices.distribute');
        $invoice=PurchaseInvoice::query()->whereIn('store_id', Store::query()->visibleTo(Auth::user())->select('id'))->with('distributions')->findOrFail($id);
        $this->editingInvoiceId=$invoice->id; $this->invoiceForm['lock_version']=$invoice->lock_version;
        $this->showReceiving = false;
        $this->showDistribution = true;
    }

    public function clearDistribution(SavePurchaseDistributionAction $action): void
    {
        $this->resetValidation();
        try {
            $action->execute((int) $this->editingInvoiceId, [], (int) $this->invoiceForm['lock_version']);
            $this->showDistribution = false;
            Flux::toast(__('Optional distribution cleared. Stock will remain in the receiving warehouse.'), variant: 'success');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            throw $exception;
        } catch (\InvalidArgumentException $exception) {
            $this->addError('distribution', $exception->getMessage());
        }
    }

    public function openReceivingReview(int $id): void
    {
        Gate::authorize('purchase_invoices.approve');
        $invoice = PurchaseInvoice::query()->whereIn('store_id', Store::query()->visibleTo(Auth::user())->select('id'))->with('lines')->findOrFail($id);
        abort_unless(in_array($invoice->status, ['submitted', 'awaiting_distribution'], true), 422);
        $this->resetValidation();
        $this->editingInvoiceId = $invoice->id;
        $this->invoiceForm['lock_version'] = $invoice->lock_version;
        $this->receivedQuantities = $invoice->lines->mapWithKeys(fn ($line) => [$line->id => \App\Support\ProductQuantity::format($line->paidQuantity())])->all();
        $this->receivedBonusQuantities = $invoice->lines->mapWithKeys(fn ($line) => [$line->id => \App\Support\ProductQuantity::format($line->bonus_quantity ?? 0)])->all();
        $this->payNowAmount = '';
        $this->payNowMethodId = '';
        $this->payNowCashAccountId = '';
        $this->showDistribution = false;
        $this->showReceiving = true;
    }

    public function approveInvoice(int $id, ApprovePurchaseInvoiceAction $action): void
    {
        $this->resetErrorBag('approval');
        try {
            Gate::authorize('purchase_invoices.approve');
            $payNow = $this->showReceiving && (int) $this->editingInvoiceId === $id && trim($this->payNowAmount) !== '';
            if ($payNow) {
                $selectedPayNowMethod = \App\Modules\Platform\Models\PaymentMethod::query()->where('status', 'active')->find((int) $this->payNowMethodId);
                $payNowRequiredType = PaymentMethodSemantics::requiredCashAccountType($selectedPayNowMethod?->type);
                $isAr = str_starts_with(app()->getLocale(), 'ar');
                $this->validate([
                    'payNowAmount' => 'required|decimal:0,2|gt:0',
                    'payNowMethodId' => 'required|integer|exists:payment_methods,id',
                    'payNowCashAccountId' => $payNowRequiredType !== null ? 'required|integer|exists:cash_accounts,id' : 'nullable|integer|exists:cash_accounts,id',
                ], attributes: [
                    'payNowCashAccountId' => match ($payNowRequiredType) {
                        'bank' => $isAr ? 'الحساب البنكي' : 'Bank account',
                        'wallet' => $isAr ? 'المحفظة الإلكترونية' : 'Electronic wallet',
                        default => $isAr ? 'الخزينة النقدية' : 'Cash account',
                    },
                ]);
            }
            \Illuminate\Support\Facades\DB::transaction(function () use ($id, $action, $payNow): void {
                $invoice = PurchaseInvoice::query()->findOrFail($id);
                $wasApproved = $invoice->status === 'approved';
                $version = $invoice->lock_version;
                if (($this->showReceiving || $this->showDistribution) && (int) $this->editingInvoiceId === $id) {
                    $version = (int) $this->invoiceForm['lock_version'];
                }
                if ($this->showReceiving && (int) $this->editingInvoiceId === $id && $invoice->status !== 'approved') {
                    $invoice = app(\App\Modules\Purchasing\Actions\SavePurchaseReceivingAction::class)->execute($id, $this->receivedQuantities, $version, $this->receivedBonusQuantities);
                    $version = $invoice->lock_version;
                }
                $approved = $action->execute($id, $version);
                // Owner-approved: record the supplier payment in the same transaction. If it fails, the approval is rolled back too.
                if ($payNow && ! $wasApproved) {
                    $method = \App\Modules\Platform\Models\PaymentMethod::query()->where('status', 'active')->findOrFail((int) $this->payNowMethodId);
                    $company = \App\Modules\Platform\Models\Company::query()->findOrFail((int) $approved->store->company_id);
                    app(\App\Modules\Purchasing\Actions\RecordSupplierPaymentAction::class)->execute(
                        Auth::user(),
                        $approved->supplier,
                        $method,
                        bcadd($this->payNowAmount, '0', 2),
                        [],
                        'PURCHASE-INVOICE-PAY-NOW:'.$approved->id,
                        now()->toDateString(),
                        strtoupper((string) ($approved->currency_code ?: 'EGP')),
                        $this->payNowCashAccountId !== '' ? (int) $this->payNowCashAccountId : null,
                        $approved->invoice_number,
                        company: $company,
                    );
                }
            });
            $this->showReceiving = false;
            $this->showDistribution = false;
            Flux::toast(isset($payNow) && $payNow ? __('Purchase invoice approved and the supplier payment recorded.') : __('Purchase invoice approved.'), variant: 'success');
            $this->payNowAmount = '';
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->addError('approval', collect($exception->errors())->flatten()->first() ?: (str_starts_with(app()->getLocale(), 'ar') ? 'تعذر اعتماد الفاتورة. راجع الكميات المستلمة.' : 'Unable to approve this invoice. Please review the received quantities.'));
        } catch (\InvalidArgumentException $exception) {
            $this->addError('approval', $exception->getMessage());
        } catch (Throwable $exception) {
            report($exception);
            $this->addError('approval', str_starts_with(app()->getLocale(), 'ar') ? 'تعذر اعتماد الفاتورة. حاول مرة أخرى أو تواصل مع الدعم.' : 'Unable to approve this invoice. Please try again or contact support.');
        }
    }

    public function openTransitionModal(string $type, int $id): void
    {
        Gate::authorize(match ($type) {
            'reject' => 'purchase_invoices.approve',
            'cancel' => 'purchase_invoices_supplier_returns.cancel',
            'reverse' => 'purchase_invoices.reverse',
            default => throw new InvalidArgumentException(__('Unsupported invoice transition.')),
        });
        $this->transitionType = $type;
        $this->transitionInvoiceId = $id;
        $this->transitionReason = '';
        $this->resetValidation();
        $this->showTransitionModal = true;
    }

    public function deleteDraft(int $id, DeletePurchaseDraftAction $delete): void
    {
        Gate::authorize('purchase_invoices.draft');
        $delete->execute($id, (int) Auth::id());
        Flux::toast(__('Draft purchase invoice deleted.'), variant: 'success');
    }

    public function executeTransition(RejectPurchaseInvoiceAction $reject, CancelPurchaseInvoiceAction $cancel, ReversePurchaseInvoiceAction $reverse): void
    {
        $this->validate(['transitionReason' => 'required|string|min:3|max:500']);
        $invoice = PurchaseInvoice::query()->findOrFail($this->transitionInvoiceId);
        try {
            match ($this->transitionType) {
                'reject' => $reject->execute($invoice->id, $this->transitionReason, $invoice->lock_version),
                'cancel' => $cancel->execute($invoice->id, $this->transitionReason, $invoice->lock_version),
                'reverse' => $reverse->execute($invoice->id, $this->transitionReason, $invoice->lock_version),
                default => throw new InvalidArgumentException(__('Unsupported invoice transition.')),
            };
            $this->showTransitionModal = false;
            Flux::toast(__('Invoice transition completed.'), variant: 'success');
        } catch (Throwable $exception) {
            Flux::toast(\App\Support\UserSafeError::message($exception), variant: 'danger');
        }
    }

    public function render(): View
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);
        $stores = Store::query()->visibleTo($actor)->where('status', 'active')->orderBy('name_en')->get();
        $visibleStoreIds = $stores->pluck('id')->all();
        $showList = ! ($this->showFormModal || $this->showDistribution || $this->showReceiving);

        $linkedPaymentsByInvoice = [];
        if ($showList) {
            $invoices = PurchaseInvoice::query()
                ->whereIn('store_id', $visibleStoreIds)
                ->with(['supplier', 'store', 'lines.distributions', 'distributions.destination'])
                ->when($this->search !== '', fn ($query) => $query->where(function ($query): void {
                    $query->where('supplier_reference', 'like', '%'.$this->search.'%')
                        ->orWhere('invoice_number', 'like', '%'.$this->search.'%');
                }))
                ->when($this->statusFilter !== 'all', fn ($query) => $query->where('status', $this->statusFilter))
                ->when($this->supplierFilter !== 'all', fn ($query) => $query->where('supplier_id', (int) $this->supplierFilter))
                ->when($this->storeFilter !== 'all', fn ($query) => $query->where('store_id', (int) $this->storeFilter))
                ->when($this->dateFrom !== '', fn ($query) => $query->whereDate('invoice_date', '>=', $this->dateFrom))
                ->when($this->dateTo !== '', fn ($query) => $query->whereDate('invoice_date', '<=', $this->dateTo))
                ->latest()
                ->paginate(20);

            $approvedPageIds = $invoices->getCollection()->where('status', 'approved')->pluck('id')->all();
            if ($approvedPageIds !== []) {
                $paymentRows = SupplierPayment::query()
                    ->with(['paymentMethod', 'shift', 'cashAccount'])
                    ->where('status', 'approved')
                    ->where(function ($q) use ($approvedPageIds): void {
                        foreach ($approvedPageIds as $invId) {
                            $prefix = SupplierPayment::INVOICE_PAY_NOW_PREFIX.$invId;
                            $q->orWhere('idempotency_key', $prefix)
                                ->orWhere('idempotency_key', 'like', $prefix.':%');
                        }
                    })
                    ->orderByDesc('id')
                    ->get();
                foreach ($paymentRows as $pRow) {
                    if (preg_match('/^PURCHASE-INVOICE-PAY-NOW:(\d+)(?::|$)/', (string) $pRow->idempotency_key, $m)) {
                        $invKey = (int) $m[1];
                        $linkedPaymentsByInvoice[$invKey] ??= $pRow;
                    }
                }
            }
        } else {
            $invoices = new \Illuminate\Pagination\LengthAwarePaginator([], 0, 20);
        }

        $receivingInvoice = $this->showReceiving && $this->editingInvoiceId ? PurchaseInvoice::query()->whereIn('store_id', $visibleStoreIds)->with(['lines.product','store'])->find($this->editingInvoiceId) : null;
        $adjustInvoice = $this->showPaymentAdjustModal && $this->paymentAdjustInvoiceId ? PurchaseInvoice::query()->whereIn('store_id', $visibleStoreIds)->with('store')->find($this->paymentAdjustInvoiceId) : null;
        $needPayNowOptions = $this->showReceiving || $this->showFormModal || $this->showPaymentAdjustModal;
        $payNowActiveShift = null;
        $payNowCompanyId = 0;
        $payNowCurrency = 'EGP';
        if ($needPayNowOptions) {
            $payNowStore = $adjustInvoice?->store ?? $receivingInvoice?->store ?? ($this->invoiceForm['store_id'] !== '' ? $stores->firstWhere('id', (int) $this->invoiceForm['store_id']) : ($stores->count() === 1 ? $stores->first() : null));
            $payNowCompanyId = (int) ($payNowStore?->company_id ?: $stores->first()?->company_id ?: 0);
            $payNowCurrency = strtoupper((string) ($adjustInvoice?->currency_code ?: ($receivingInvoice?->currency_code ?: ($this->invoiceForm['currency_code'] ?: 'EGP'))));
            if ($payNowCompanyId > 0) {
                $drawerResolver = app(\App\Modules\Retail\Support\ActivePosDrawerResolver::class);
                $payNowActiveShift = $drawerResolver->resolveForCashOperation($actor, $payNowCompanyId, $payNowCurrency, $payNowStore?->id);
            }
        }
        $payNowMethods = $needPayNowOptions ? \App\Modules\Platform\Models\PaymentMethod::query()->where('status', 'active')->whereNotIn('type', ['gift_card'])->orderBy('id')->get() : collect();
        $payNowAllAccounts = $needPayNowOptions
            ? \App\Modules\CashControl\Models\CashAccount::query()
                ->when($payNowCompanyId > 0, fn ($q) => $q->where('company_id', $payNowCompanyId))
                ->whereRaw('UPPER(currency_code) = ?', [$payNowCurrency])
                ->whereIn('type', ['cash', 'bank', 'wallet'])
                ->where('status', 'active')
                ->orderBy('id')
                ->get()
            : collect();
        $payNowSelectedMethod = $needPayNowOptions && filled($this->payNowMethodId) ? $payNowMethods->firstWhere('id', (int) $this->payNowMethodId) : null;
        $paymentAdjustSelectedMethod = $this->showPaymentAdjustModal && filled($this->paymentAdjustMethodId) ? $payNowMethods->firstWhere('id', (int) $this->paymentAdjustMethodId) : null;

        $lineProductIds = $this->showFormModal
            ? collect($this->lineItems)->pluck('product_id')->filter()->map(fn ($id): int => (int) $id)->unique()->all()
            : [];
        $lineProducts = $lineProductIds === []
            ? collect()
            : Product::query()->with('productUnits.unit')->whereIn('id', $lineProductIds)->get()->keyBy('id');

        return view('purchasing.invoices', [
            'invoices' => $invoices,
            'linkedPaymentsByInvoice' => $linkedPaymentsByInvoice,
            'suppliers' => Supplier::query()->where('status', 'active')->orderBy('name_en')->get(),
            'stores' => $stores,
            'productResults' => $this->searchProducts($actor),
            'lineProducts' => $lineProducts,
            'categories' => $this->showQuickProduct ? Category::query()->where('status','active')->orderBy('name_en')->get() : collect(),
            'brands' => $this->showQuickProduct ? Brand::query()->where('status','active')->orderBy('name_en')->get() : collect(),
            'payNowMethods' => $payNowMethods,
            'payNowCashAccounts' => $payNowAllAccounts->where('type', 'cash')->values(),
            'payNowBankAccounts' => $payNowAllAccounts->where('type', 'bank')->values(),
            'payNowWalletAccounts' => $payNowAllAccounts->where('type', 'wallet')->values(),
            'payNowMethodIsCash' => $payNowSelectedMethod?->isCash() ?? false,
            'payNowRequiredAccountType' => PaymentMethodSemantics::requiredCashAccountType($payNowSelectedMethod?->type),
            'paymentAdjustMethodIsCash' => $paymentAdjustSelectedMethod?->isCash() ?? false,
            'paymentAdjustRequiredAccountType' => PaymentMethodSemantics::requiredCashAccountType($paymentAdjustSelectedMethod?->type),
            'payNowActiveShift' => $payNowActiveShift,
            'receivingInvoice' => $receivingInvoice,
            'distributionInvoice' => $this->showDistribution && $this->editingInvoiceId ? PurchaseInvoice::query()->whereIn('store_id', $visibleStoreIds)->with(['lines.product','distributions.destination'])->find($this->editingInvoiceId) : null,
            'invoicePreview' => $this->showFormModal
                ? $this->invoicePreview()
                : ['lines' => [], 'unitCosts' => [], 'subtotal' => '0.0000', 'discount' => '0.0000', 'charges' => '0.0000', 'total' => '0.0000'],
        ]);
    }

    public function formatQuantity(string|int|float|null $quantity): string
    {
        return \App\Support\ProductQuantity::format($quantity);
    }

    private function searchProducts(User $actor): \Illuminate\Support\Collection
    {
        $term = trim($this->productSearch);
        if (mb_strlen($term) < 3) return collect();

        $companyId = Store::query()->visibleTo($actor)
            ->when(filled($this->invoiceForm['store_id']), fn ($query) => $query->whereKey((int) $this->invoiceForm['store_id']))
            ->where('status', 'active')->value('company_id');
        if (! $companyId) return collect();

        $escaped = addcslashes($term, '\\%_');
        $prefix = $escaped.'%';
        $contained = '%'.$escaped.'%';
        $tokens = collect(preg_split('/\s+/u', $term) ?: [])->filter()->take(4);

        return Product::query()->sellable()
            ->with(['barcodes' => fn ($query) => $query->where('status', 'active')->orderByDesc('is_primary')])
            ->where(function ($query) use ($term, $prefix, $contained, $tokens): void {
                $query->where('item_code', $term)->orWhere('model_number', $term)
                    ->orWhere('item_code', 'like', $prefix)->orWhere('model_number', 'like', $prefix)
                    ->orWhere('item_code', 'like', $contained)->orWhere('model_number', 'like', $contained)
                    ->orWhereHas('barcodes', fn ($barcodes) => $barcodes->where('status', 'active')->where(function ($query) use ($term, $prefix, $contained): void {
                        $query->where('barcode', $term)->orWhere('barcode', 'like', $prefix)->orWhere('barcode', 'like', $contained);
                    }))
                    ->orWhere(function ($names) use ($tokens): void {
                        foreach ($tokens as $token) {
                            $escapedToken = addcslashes((string) $token, '\\%_');
                            $names->orWhere('name_ar', 'like', $escapedToken.'%')->orWhere('name_ar', 'like', '% '.$escapedToken.'%')
                                ->orWhere('name_en', 'like', $escapedToken.'%')->orWhere('name_en', 'like', '% '.$escapedToken.'%');
                        }
                    });
            })
            ->orderByRaw('CASE WHEN item_code = ? OR model_number = ? OR EXISTS (SELECT 1 FROM barcodes WHERE barcodes.product_id = products.id AND barcodes.status = ? AND barcodes.barcode = ?) THEN 0 WHEN item_code LIKE ? OR model_number LIKE ? OR EXISTS (SELECT 1 FROM barcodes WHERE barcodes.product_id = products.id AND barcodes.status = ? AND barcodes.barcode LIKE ?) THEN 1 ELSE 2 END', [$term,$term,'active',$term,$prefix,$prefix,'active',$prefix])
            ->orderBy('item_code')->limit(20)->get();
    }

    /** @return array<string, string> */
    private function emptyLine(): array
    {
        return [
            'product_id' => '',
            'product_unit_id' => '',
            'purchase_order_line_id' => '',
            'quantity' => '1',
            'unit_cost' => '',
            'base_consumer_price' => '0',
            'discount_type' => '',
            'discount_value' => '0',
            'bonus_quantity' => '0',
            'price_source' => 'none',
            'price_date' => '',
            'price_currency' => '',
        ];
    }

    /** @return array{lines: array<int, string>, unitCosts: array<int, string>, subtotal: string, discount: string, total: string} */
    private function invoicePreview(): array
    {
        $calculator = app(PurchaseInvoiceCalculator::class);
        $lines = [];
        $unitCosts = [];
        $subtotal = '0.0000';
        $discount = '0.0000';
        $total = '0.0000';
        $charges = '0.0000';
        foreach ($this->invoiceCharges as $charge) {
            $chargeAmount = trim((string) ($charge['amount'] ?? ''));
            if (is_numeric($chargeAmount)) {
                $charges = bcadd($charges, bcadd($chargeAmount, '0', 4), 4);
            }
        }

        $previewProductIds = collect($this->lineItems)->pluck('product_id')->filter()->unique()->all();
        $previewUnitIds = collect($this->lineItems)->pluck('product_unit_id')->filter()->unique()->all();
        $previewProducts = $previewProductIds === []
            ? collect()
            : Product::query()->whereIn('id', $previewProductIds)->get()->keyBy('id');
        $previewProductUnits = $previewUnitIds === []
            ? collect()
            : \App\Modules\Catalog\Models\ProductUnit::query()->with('unit')->whereIn('id', $previewUnitIds)->get()->keyBy('id');

        foreach ($this->lineItems as $index => $line) {
            try {
                // Same context the save action passes, so fractional (kg) quantities are not rejected in the preview.
                $previewProduct = $previewProducts->get((int) ($line['product_id'] ?? 0));
                $previewUnit = $previewProductUnits->get((int) ($line['product_unit_id'] ?? 0));
                if ($previewProduct !== null && $previewUnit !== null && (int) $previewUnit->product_id === (int) $previewProduct->id) {
                    $line['product'] = $previewProduct;
                    $line['product_unit'] = $previewUnit;
                } elseif ($previewProduct !== null) {
                    $line['product'] = $previewProduct;
                }
                $calculated = $calculator->calculateLine($line);
                $lines[$index] = $calculated['line_total'];
                // Net cost per stock unit after discount and free bonus (before landed charges).
                if (bccomp((string) $calculated['discount_amount'], '0', 4) > 0 || bccomp((string) $calculated['bonus_quantity'], '0', 6) > 0) {
                    $unitCosts[$index] = bcdiv((string) $calculated['subtotal'], (string) $calculated['quantity'], 4);
                }
                $subtotal = bcadd($subtotal, $calculated['subtotal'], 4);
                $discount = bcadd($discount, $calculated['discount_amount'], 4);
                $total = bcadd($total, $calculated['line_total'], 4);
            } catch (InvalidArgumentException|ValidationException) {
                $lines[$index] = '0.0000';
            }
        }

        $total = bcadd($total, $charges, 4);

        return compact('lines', 'unitCosts', 'subtotal', 'discount', 'charges', 'total');
    }
};
?>

<x-app.page
    :title="str_starts_with(app()->getLocale(), 'ar') ? 'فواتير المشتريات' : __('Purchase invoices')"
    :description="str_starts_with(app()->getLocale(), 'ar') ? 'راجع فواتير الموردين والاستلام والاعتمادات ضمن نطاقك.' : __('Review supplier invoices, receiving and approvals within your scope.')"
    :breadcrumbs="str_starts_with(app()->getLocale(), 'ar') ? 'المشتريات والموردون' : 'Purchasing & suppliers'"
    max-width="7xl"
    class="space-y-6"
>
    <x-slot:actions>
        <x-tables.resource-toolbar filter-target="purchase-invoices-filters">
        <flux:button href="{{ route('purchasing.invoices.readiness') }}" variant="subtle" icon="shield-check">{{ __('Invoice availability') }}</flux:button>
        @can('purchase_invoices_supplier_returns.create')
            <flux:button href="{{ route('purchasing.invoices.import') }}" variant="subtle" icon="arrow-up-tray">{{ __('Import') }}</flux:button>
        @endcan
        @can('purchase_returns.view')
            <flux:button href="{{ route('purchasing.returns') }}" variant="subtle" icon="arrow-uturn-left">{{ __('Supplier returns') }}</flux:button>
        @endcan
        @can('purchase_invoices_supplier_returns.export')
        @endcan
        @can('purchase_invoices.draft')
            <flux:button wire:click="openCreateModal" variant="primary" icon="plus">{{ __('New draft invoice') }}</flux:button>
        @endcan
        </x-tables.resource-toolbar>
    </x-slot:actions>

    <flux:callout variant="warning" icon="exclamation-triangle">
        {{ __('Drafts do not change stock or current prices. Approving the invoice records accepted stock and updates current product prices.') }}
    </flux:callout>

    @unless($showFormModal || $showDistribution || $showReceiving)
    @if($storeFilter !== 'all')
        <div class="flex items-end justify-between gap-3">
            <x-fixed-warehouse :store="$stores->firstWhere('id', (int) $storeFilter)" />
            <flux:button :href="route('purchasing.invoices', ['all_locations' => 1])" variant="subtle" wire:navigate>{{ __('Invoice history across warehouses') }}</flux:button>
        </div>
    @elseif(request()->boolean('all_locations'))
        <flux:button :href="route('purchasing.invoices')" variant="subtle" wire:navigate>{{ __('Default warehouse') }}</flux:button>
    @endif
    <flux:card id="purchase-invoices-filters" class="scroll-mt-24">
        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
            <div class="min-w-0">
                <flux:label>{{ __('Search') }}</flux:label>
                <flux:input wire:model.live.debounce.300ms="search" placeholder="{{ __('Invoice number or supplier reference') }}" />
            </div>
            <div>
                <flux:label>{{ __('Status') }}</flux:label>
                <flux:select wire:model.live="statusFilter">
                    <flux:select.option value="all">{{ __('All') }}</flux:select.option>
                    <flux:select.option value="draft">{{ __('Draft') }}</flux:select.option>
                    <flux:select.option value="submitted">{{ __('Submitted') }}</flux:select.option>
                    <flux:select.option value="awaiting_distribution">{{ __('Awaiting approval') }}</flux:select.option>
                    <flux:select.option value="approved">{{ __('Approved') }}</flux:select.option>
                    <flux:select.option value="reversed">{{ __('Reversed') }}</flux:select.option>
                    <flux:select.option value="cancelled">{{ __('Cancelled') }}</flux:select.option>
                    <flux:select.option value="rejected">{{ __('Rejected') }}</flux:select.option>
                </flux:select>
            </div>
            <flux:select wire:model.live="supplierFilter" :label="__('Supplier')"><flux:select.option value="all">{{ __('All') }}</flux:select.option>@foreach($suppliers as $supplier)<flux:select.option value="{{ $supplier->id }}">{{ str_starts_with(app()->getLocale(), 'ar') ? ($supplier->name_ar ?: '—') : ($supplier->name_en ?: '—') }}</flux:select.option>@endforeach</flux:select>
            <flux:input wire:model.live="dateFrom" type="date" :label="__('From')" />
            <flux:input wire:model.live="dateTo" type="date" :label="__('To')" />
        </div>
    </flux:card>

    <div class="space-y-4" aria-label="{{ __('Purchase invoices') }}">
        @forelse ($invoices as $invoice)
            @php($remaining=$invoice->lines->reduce(fn($total,$line)=>bcadd($total,bcsub((string)$line->quantity,$line->distributions->reduce(fn($allocated,$distribution)=>bcadd($allocated,(string)$distribution->quantity,6),'0'),6),6),'0'))
                        @php($stageOneComplete=$invoice->lines->isNotEmpty())
            @php($stage=\App\Modules\Platform\Support\UiLabel::status($invoice->status))
            @php($nextAction=match($invoice->status){'draft'=>$stageOneComplete?__('Post invoice'):__('Complete invoice'),'submitted','awaiting_distribution'=>__('Post invoice'),default=>__('No further action')})
            <flux:card class="overflow-x-auto !p-3 transition-colors hover:bg-zinc-50/70 dark:hover:bg-zinc-800/40" wire:key="invoice-card-{{ $invoice->id }}">
                <div class="grid min-w-0 grid-cols-2 items-center gap-x-3 gap-y-2 text-sm sm:grid-cols-4 md:min-w-[52rem] md:grid-cols-[3.5rem_4.5rem_6rem_5rem_5.5rem_6rem_4.5rem_5.5rem_8.5rem] md:gap-x-1 xl:grid-cols-[4rem_5rem_minmax(7rem,1fr)_6rem_6rem_6.5rem_5rem_7rem_9rem] xl:gap-x-2">
                    <div class="min-w-0" x-data="{ copied: false, async copyNumber() { try { await navigator.clipboard.writeText(this.$refs.number.textContent.trim()); this.copied = true; setTimeout(() => this.copied = false, 1500); } catch { this.copied = false; } } }">
                        <div class="text-[11px] text-text-muted">{{ __('Invoice number') }}</div>
                        <div class="flex min-w-0 items-center gap-1">
                            <strong x-ref="number" class="block min-w-0 truncate" dir="ltr" title="{{ $invoice->invoice_number ?: $invoice->supplier_reference ?: '#'.$invoice->id }}">{{ $invoice->invoice_number ?: $invoice->supplier_reference ?: '#'.$invoice->id }}</strong>
                            @if ($invoice->invoice_number)
                                <button type="button" class="inline-flex size-6 shrink-0 items-center justify-center rounded-md text-text-muted hover:text-primary focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary" x-on:click="copyNumber()" x-bind:title="copied ? '{{ str_starts_with(app()->getLocale(), 'ar') ? 'تم النسخ' : 'Copied' }}' : '{{ str_starts_with(app()->getLocale(), 'ar') ? 'نسخ رقم الفاتورة' : 'Copy invoice number' }}'" aria-label="{{ str_starts_with(app()->getLocale(), 'ar') ? 'نسخ رقم الفاتورة' : 'Copy invoice number' }}">
                                    <flux:icon.document-duplicate x-show="!copied" variant="mini" />
                                    <flux:icon.check x-show="copied" x-cloak variant="mini" class="text-emerald-600" />
                                </button>
                                <span class="sr-only" role="status" x-text="copied ? '{{ str_starts_with(app()->getLocale(), 'ar') ? 'تم النسخ' : 'Copied' }}' : ''"></span>
                            @endif
                        </div>
                    </div>
                    <div><div class="text-[11px] text-text-muted">{{ __('Status') }}</div><x-status.badge :status="$invoice->status" /></div>
                    <div class="min-w-0"><div class="text-[11px] text-text-muted">{{ str_starts_with(app()->getLocale(), 'ar') ? 'المورد' : 'Supplier' }}</div><div class="break-words leading-tight" title="{{ \App\Support\HumanName::name($invoice->supplier) }}">{{ \App\Support\HumanName::name($invoice->supplier) }}</div></div>
                    <div class="min-w-0"><div class="text-[11px] text-text-muted">{{ __('Store') }}</div><div class="break-words leading-tight" title="{{ \App\Support\HumanName::name($invoice->store) }}">{{ \App\Support\HumanName::name($invoice->store) }}</div></div>
                    <div><div class="text-[11px] text-text-muted">{{ __('Date') }}</div><div class="whitespace-nowrap tabular-nums" dir="ltr">{{ $invoice->invoice_date?->format('Y-m-d') }}</div></div>
                    <div><div class="text-[11px] text-text-muted">{{ __('Total') }}</div><x-money :amount="$invoice->total_amount" :currency="$invoice->currency_code" />@if($invoice->status === 'approved' && isset($linkedPaymentsByInvoice[$invoice->id]))<div class="mt-0.5 text-[11px] font-semibold text-emerald-700 dark:text-emerald-300" dir="ltr">{{ __('Paid with invoice:') }} {{ number_format((float) $linkedPaymentsByInvoice[$invoice->id]->amount, 2) }} {{ $linkedPaymentsByInvoice[$invoice->id]->currency_code }}</div>@endif</div>
                    <div class="min-w-0"><div class="text-[11px] text-text-muted">{{ __('Current stage') }}</div><div class="break-words font-medium leading-tight">{{ $stage }}</div></div>
                    <div class="min-w-0"><div class="text-[11px] text-text-muted">{{ __('Next required action') }}</div><div class="break-words font-medium leading-tight">{{ $nextAction }}</div></div>
                    <div class="col-span-2 min-w-0 md:col-span-1"><div class="text-[11px] text-text-muted">{{ __('Actions') }}</div><div class="flex items-center gap-1 whitespace-nowrap pb-1">
                            @if ($invoice->status === 'draft')
                                @if($stageOneComplete)
                                    @can('purchase_invoices.draft')
                                        <flux:button size="sm" variant="primary" wire:click="postInvoice({{ $invoice->id }})" wire:loading.attr="disabled" wire:target="postInvoice" wire:confirm="{{ __('Post this invoice to stock and the supplier account now?') }}">{{ __('Post invoice') }}</flux:button>
                                    @else
                                        <flux:button size="sm" disabled>{{ __('Post invoice') }}</flux:button>
                                    @endcan
                                @else
                                    <flux:button size="sm" variant="primary" wire:click="openEditModal({{ $invoice->id }})">{{ __('Complete invoice') }}</flux:button>
                                @endif
                            @elseif (in_array($invoice->status, ['submitted','awaiting_distribution'], true))
                                @can('purchase_invoices.draft')
                                    <flux:button size="sm" variant="primary" wire:click="postInvoice({{ $invoice->id }})" wire:loading.attr="disabled" wire:target="postInvoice" wire:confirm="{{ __('Post this invoice to stock and the supplier account now?') }}">{{ __('Post invoice') }}</flux:button>
                                @else
                                    <flux:button size="sm" disabled>{{ __('Post invoice') }}</flux:button>
                                @endcan
                            @elseif ($invoice->status === 'approved')
                                @can('purchase_invoices.approve')
                                    {{-- Direct supplier payment shortcut: settles against the supplier running account (no allocation). --}}
                                    <flux:button size="sm" variant="primary" icon="banknotes" :href="route('feed-store.operations', ['operation' => 'supplier_payment', 'supplier_id' => $invoice->supplier_id, 'company_id' => $invoice->store?->company_id, 'currency_code' => $invoice->currency_code ?: 'EGP', 'amount' => bcadd((string) $invoice->total_amount, '0', 2)]).'#supplier-payment'" :title="__('Pay supplier')">{{ __('Pay supplier') }}</flux:button>
                                @endcan
                            @endif
                            <flux:dropdown position="bottom" align="end">
                                <flux:button size="sm" variant="subtle" icon="ellipsis-horizontal" aria-label="{{ str_starts_with(app()->getLocale(), 'ar') ? 'إجراءات إضافية' : 'Secondary actions' }}" />
                                <flux:menu>
                                    @can('purchase_invoices_supplier_returns.print')
                                        <flux:menu.item :href="route('purchasing.invoices.print', $invoice)" target="_blank" icon="printer">{{ __('Print') }}</flux:menu.item>
                                    @endcan
                                    @if ($invoice->status === 'draft')
                                        @if($stageOneComplete)
                                            <flux:menu.item as="button" type="button" wire:click="openEditModal({{ $invoice->id }})" icon="pencil-square">{{ __('Edit') }}</flux:menu.item>
                                        @endif
                                        @can('purchase_invoices_supplier_returns.cancel')
                                            <flux:menu.item as="button" type="button" wire:click="openTransitionModal('cancel', {{ $invoice->id }})">{{ __('Cancel') }}</flux:menu.item>
                                        @endcan
                                        @can('purchase_invoices.draft')
                                            <flux:menu.separator />
                                            <flux:menu.item as="button" type="button" icon="trash" class="!text-red-700 dark:!text-red-400" wire:click="deleteDraft({{ $invoice->id }})" wire:confirm="{{ __('Delete this unsubmitted draft?') }}">{{ __('Delete draft') }}</flux:menu.item>
                                        @endcan
                                    @elseif (in_array($invoice->status, ['submitted','awaiting_distribution'], true))
                                        @if($invoice->distributions->isNotEmpty())
                                            @can('purchase_invoices.distribute')
                                                <flux:menu.item as="button" type="button" wire:click="openDistribution({{ $invoice->id }})">{{ __('Saved distribution') }}</flux:menu.item>
                                            @endcan
                                        @endif
                                        @can('purchase_invoices.approve')
                                            <flux:menu.item as="button" type="button" wire:click="openTransitionModal('reject', {{ $invoice->id }})">{{ __('Reject') }}</flux:menu.item>
                                        @endcan
                                        @can('purchase_invoices_supplier_returns.cancel')
                                            <flux:menu.item as="button" type="button" wire:click="openTransitionModal('cancel', {{ $invoice->id }})">{{ __('Cancel') }}</flux:menu.item>
                                        @endcan
                                    @elseif ($invoice->status === 'approved')
                                        @if (auth()->user()?->can('purchase_invoices.reverse') && auth()->user()?->can('purchase_invoices.draft'))
                                            <flux:menu.item as="button" type="button" icon="pencil-square" wire:click="openAmendModal({{ $invoice->id }})">{{ __('Edit invoice (items / cash)') }}</flux:menu.item>
                                        @endif
                                        @can('purchase_invoices.approve')
                                            <flux:menu.item as="button" type="button" icon="banknotes" wire:click="openPaymentAdjustModal({{ $invoice->id }})">{{ __('Edit cash payment only') }}</flux:menu.item>
                                        @endcan
                                        @can('purchase_invoices.print_labels')
                                            @foreach($invoice->distributions->whereNotNull('effective_selling_price')->unique('destination_store_id') as $allocation)
                                                <flux:menu.item :href="route('purchasing.invoices.destination-labels',[$invoice,$allocation->destination_store_id])">{{ __('Labels') }} · {{ str_starts_with(app()->getLocale(), 'ar')?$allocation->destination?->name_ar:($allocation->destination?->name_en?:$allocation->destination?->name_ar) }}</flux:menu.item>
                                            @endforeach
                                        @endcan
                                        @can('purchase_invoices.reverse')
                                            <flux:menu.separator />
                                            <flux:menu.item as="button" type="button" class="!text-red-700 dark:!text-red-400" wire:click="openTransitionModal('reverse', {{ $invoice->id }})">{{ __('Reverse') }}</flux:menu.item>
                                        @endcan
                                    @else
                                        <flux:menu.item disabled>{{ __('Locked') }}</flux:menu.item>
                                    @endif
                                </flux:menu>
                            </flux:dropdown>
                        </div>
                    </div>
                </div>
            </flux:card>
        @empty
            <flux:card><div class="flex flex-col items-center gap-2 py-10 text-center"><flux:icon name="document-text" class="size-8 text-text-muted" /><flux:heading size="sm">{{ __('No purchase invoices yet.') }}</flux:heading><x-context-help :title="__('No purchase invoices yet.')" :label="__('Open contextual help')"><p>{{ __('Create a draft invoice to begin reviewing purchases.') }}</p></x-context-help></div></flux:card>
        @endforelse
        <x-tables.pagination :paginator="$invoices" />
    </div>
    @endunless

    @if ($showFormModal)
        <flux:card class="space-y-3 p-3 sm:p-4" aria-label="{{ __('Stage 1 — Purchase invoice') }}" data-purchase-invoice-editor x-on:purchase-line-label-ready.window="if (window.purchaseLabelWindow) { window.purchaseLabelWindow.location = $event.detail.url; window.purchaseLabelWindow = null }" x-on:purchase-line-label-error.window="window.purchaseLabelWindow?.close(); window.purchaseLabelWindow = null">
            <form wire:submit.prevent="saveInvoice" wire:confirm="{{ $amendingInvoiceId ? __('Reverse the original invoice and post the amended version now?') : __('Post this invoice to stock and the supplier account now?') }}" class="space-y-4" data-product-line-editor data-authoritative-financial-preview data-autofocus="true"
                x-data="{
                    get lookupSupplier() {
                        const selected = this.$wire.invoiceForm.supplier_id
                        const confirmed = this.$wire.confirmedSupplierId
                        // Keep existing lines on their confirmed supplier until the user approves repricing.
                        if (confirmed && selected !== confirmed && this.$wire.lineItems.some(line => line.product_id)) return confirmed
                        return selected || ''
                    },
                    get lookupReady() {
                        return !!this.lookupSupplier && !!this.$wire.invoiceForm.store_id
                    }
                }">
                <div class="flex flex-wrap items-center justify-between gap-2"><flux:heading size="lg">{{ $amendingInvoiceId ? __('Edit approved purchase invoice') : __('Stage 1 — Purchase invoice') }}</flux:heading><x-context-help :title="__('Stage 1 — Purchase invoice')" :label="__('Open contextual help')"><p>{{ __('Scan or search products, then save the invoice safely as a draft.') }}</p><p>{{ __('Purchase cost uses only the latest approved cost for this product and supplier in the current company. If no history exists, the cost starts at zero.') }}</p><p>{{ __('The Base Consumer Price List 0 value is a separate selling price and is never used as purchase cost. Line and invoice totals use the supplier-gross unit cost, less any configured discount.') }}</p></x-context-help></div>
                @if ($amendingInvoiceId)
                    <flux:callout icon="pencil-square" variant="warning">
                        {{ __('Amending approved invoice :number — saving reverses the old invoice and posts the edited version atomically. Cancelling leaves the original invoice untouched.', ['number' => $amendingInvoiceNumber]) }}
                    </flux:callout>
                    <div>
                        <flux:input wire:model="amendReason" :label="__('Amendment reason')" :placeholder="__('e.g. Adjusted quantity, price, or cash paid')" required />
                        <flux:error name="amendReason" />
                    </div>
                @endif
                @if (filled($invoiceForm['purchase_order_id']))
                    <input type="hidden" wire:model="invoiceForm.purchase_order_id" />
                    <flux:callout icon="inbox-arrow-down" variant="info">
                        {{ __('Receiving purchase order :id', ['id' => $invoiceForm['purchase_order_id']]) }}
                    </flux:callout>
                @endif
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-[minmax(13rem,1.4fr)_minmax(13rem,1.35fr)_10.5rem_minmax(12rem,1fr)_7rem]" data-invoice-metadata>
                    <flux:select wire:model.live="invoiceForm.supplier_id" :label="__('Supplier')" :disabled="filled($invoiceForm['purchase_order_id'])">
                        <flux:select.option value="">{{ __('Select supplier') }}</flux:select.option>
                        @foreach ($suppliers as $supplier)
                            <flux:select.option value="{{ $supplier->id }}">{{ str_starts_with(app()->getLocale(), 'ar') ? ($supplier->name_ar ?: '—') : ($supplier->name_en ?: '—') }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <div>
                        <x-fixed-warehouse :store="$stores->firstWhere('id', (int) $invoiceForm['store_id'])" :label="__('Receiving warehouse')" />
                        <flux:error name="invoiceForm.store_id" />
                    </div>
                    <flux:input wire:model="invoiceForm.invoice_date" type="date" :label="__('Invoice date')" />
                    <flux:input wire:model="invoiceForm.supplier_reference" :label="__('Supplier invoice reference')" />
                    <div><span class="text-xs font-semibold">{{ __('Currency') }}</span><div class="mt-1 flex h-10 items-center rounded-lg bg-zinc-100 px-3 font-mono text-sm dark:bg-zinc-800">{{ $invoiceForm['currency_code'] ?: '—' }}</div></div>
                </div>

                <div class="space-y-2 border-t border-border pt-3">
                    <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                        <flux:heading size="base">{{ __('Invoice lines') }}</flux:heading>
                        <div class="flex flex-wrap items-center justify-end gap-3">
                            <flux:checkbox wire:model.live="supplierProductsOnly" :label="__('Filter to this supplier\'s products only')" :disabled="blank($invoiceForm['supplier_id'])" />
                            <flux:button type="button" size="xs" variant="subtle" icon="plus" wire:click="addLine" data-add-line :disabled="blank($invoiceForm['supplier_id'])">{{ __('Add item') }}</flux:button>
                            @can('products_categories_brands.create')
                                <flux:button type="button" wire:click="openQuickProduct" size="xs" variant="primary" icon="plus" :disabled="blank($invoiceForm['supplier_id'])">{{ __('Create product') }}</flux:button>
                            @endcan
                        </div>
                    </div>

                    @cannot('purchase_invoices.change_cost')
                        <p class="text-sm text-amber-700 dark:text-amber-300">{{ __('Purchase cost editing is unavailable for your role.') }} {{ __('Ask a System Administrator to grant purchase cost editing in role permissions.') }}</p>
                    @endcannot
                    <div class="max-h-[32rem] overflow-auto rounded-lg border border-border" data-invoice-lines-scroll>
                        {{-- Each field carries its own label; the product takes a full row so its name stays readable on desktop. --}}
                        <div class="space-y-1.5 p-1.5">
                            @foreach ($lineItems as $index => $line)
                            <div class="grid grid-cols-12 items-start gap-1.5 rounded-md bg-zinc-50 p-2 lg:items-end lg:grid-cols-[minmax(5rem,1fr)_5.5rem_5.5rem_7.5rem_7rem_6rem_5.5rem_7rem_4rem] dark:bg-zinc-800/40" wire:key="invoice-line-{{ $index }}" data-product-line data-product-value="{{ $line['product_id'] ?? '' }}">
                                <div class="col-span-12 min-w-0 lg:col-span-full [&_[data-product-label]]:text-sm [&_[data-product-search]]:h-12 [&_[data-product-search]]:text-base [&_[data-product-search]]:font-semibold">
                                    @php($lineProduct=$lineProducts->get((int)($line['product_id'] ?? 0)))
                                    <x-product-line-lookup wire:model.live="lineItems.{{ $index }}.product_id" :value="$line['product_id'] ?? ''" :display="$lineProduct ? ((str_starts_with(app()->getLocale(), 'ar') ? ($lineProduct->name_ar ?: $lineProduct->name_en) : ($lineProduct->name_en ?: $lineProduct->name_ar)).' · '.$lineProduct->item_code) : ''" :required="true" :purchasing="true" result-presentation="name-code" :invoice-lookup="true" :supplier-id="$invoiceForm['supplier_id']" :supplier-only="$supplierProductsOnly" :currency-code="$invoiceForm['currency_code']" :company-id="filled($invoiceForm['store_id']) ? (string) ($stores->firstWhere('id', (int) $invoiceForm['store_id'])?->company_id ?? '') : ''" :disabled="blank($invoiceForm['supplier_id']) || blank($invoiceForm['store_id'])" x-on:product-selected="$wire.selectInvoiceProduct({{ $index }}, $event.detail.id)" x-on:product-lookup-empty="$wire.openQuickProduct($event.detail.term, {{ $index }})" x-on:invoice-line-search-focus.window="if($event.detail.index==={{ $index }})$nextTick(()=>$el.querySelector('[data-product-search]')?.focus())" />
                                </div>
                                @if($lineProduct?->productUnits->isNotEmpty())
                                    <div class="col-span-4 sm:col-span-2 lg:col-auto">
                                        <label class="text-xs font-semibold">{{ __('Unit') }}</label>
                                        <select wire:model="lineItems.{{ $index }}.product_unit_id" class="mt-1 h-10 w-full rounded-lg border-zinc-300 bg-white text-sm dark:border-zinc-700 dark:bg-zinc-900" required>
                                            @foreach($lineProduct->productUnits as $productUnit)
                                                <option value="{{ $productUnit->id }}">{{ str_starts_with(app()->getLocale(), 'ar') ? $productUnit->unit->name_ar : $productUnit->unit->name_en }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                @else
                                    <div class="hidden lg:block" aria-hidden="true"></div>
                                @endif
                                <div class="col-span-4 sm:col-span-2 lg:col-auto" x-on:invoice-line-focus.window="if($event.detail.index==={{$index}})$nextTick(()=>$el.querySelector('input')?.focus())"><label class="text-xs font-semibold">{{ __('Quantity') }}</label><input wire:model.live.debounce.150ms="lineItems.{{ $index }}.quantity" data-line-quantity type="number" min="0.000001" step="any" class="mt-1 h-10 w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900" required /></div>
                                <div class="col-span-4 sm:col-span-2 lg:col-auto"><label class="text-xs font-semibold" for="invoice-line-bonus-{{ $index }}">{{ __('Bonus (free)') }}</label><input id="invoice-line-bonus-{{ $index }}" wire:model.live.debounce.150ms="lineItems.{{ $index }}.bonus_quantity" data-line-step data-line-bonus type="number" min="0" step="any" title="{{ __('Free units from the supplier: they raise stock without raising the invoice total.') }}" class="mt-1 h-10 w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900" /></div>
                                <div class="col-span-4 min-w-[7.5rem] sm:col-span-2 lg:col-auto"><label class="text-xs font-semibold">{{ __('Purchase unit cost (tax-inclusive)') }}</label><input wire:model.live="lineItems.{{ $index }}.unit_cost" wire:change="$set('lineItems.{{ $index }}.price_source','manual_authorized_cost')" data-line-price data-price-kind="cost" data-purchase-cost-input type="number" min="0" step="0.0001" placeholder="{{ __('Enter cost') }}" inputmode="decimal" class="mt-1 h-10 w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900" @disabled(!Gate::allows('purchase_invoices.change_cost')) required /><p class="mt-0.5 text-[10px] leading-tight text-zinc-500" data-price-source>{{ match($line['price_source'] ?? 'none') { 'last_supplier_price' => __('Last supplier price'), 'fallback_cost' => __('Current product cost'), 'saved_draft_cost' => __('Saved draft cost'), 'manual_authorized_cost' => __('Manually authorized cost'), default => __('No saved supplier price or fallback cost') } }}@if(filled($line['price_date'] ?? '')) · <span dir="ltr">{{ $line['price_date'] }}</span>@endif @if(filled($line['price_currency'] ?? '')) · <span dir="ltr">{{ $line['price_currency'] }}</span>@endif</p></div>
                                <div class="col-span-4 sm:col-span-2 lg:col-auto"><label class="text-xs font-semibold">{{ __('Base Consumer Price List 0') }}</label><input wire:model.live.debounce.300ms="lineItems.{{ $index }}.base_consumer_price" data-line-step type="number" min="0" step="0.001" class="mt-1 h-10 w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900" @disabled(!Gate::allows('purchase_invoices.change_list0_price')) required /></div>
                                <div class="col-span-6 sm:col-span-3 lg:col-auto"><label class="text-xs font-semibold">{{ __('Discount type') }}</label><select wire:model.live="lineItems.{{ $index }}.discount_type" data-line-discount-type data-line-step @disabled(filled($line['purchase_order_line_id'] ?? '')) title="{{ filled($line['purchase_order_line_id'] ?? '') ? __('Discount comes from the purchase order.') : '' }}" class="mt-1 h-10 w-full rounded-lg border-zinc-300 bg-white text-sm disabled:opacity-60 dark:border-zinc-700 dark:bg-zinc-900"><option value="">{{ __('None') }}</option><option value="percentage">{{ __('Percentage') }}</option><option value="amount">{{ __('Amount') }}</option></select></div>
                                <div class="col-span-3 sm:col-span-2 lg:col-auto"><label class="text-xs font-semibold">{{ __('Discount') }}</label><input wire:model.live="lineItems.{{ $index }}.discount_value" data-line-discount data-line-step type="number" min="0" step="0.0001" @disabled(filled($line['purchase_order_line_id'] ?? '')) class="mt-1 h-10 w-full rounded-lg border-zinc-300 text-sm disabled:opacity-60 dark:border-zinc-700 dark:bg-zinc-900" />@if (filled($line['purchase_order_line_id'] ?? ''))<small class="mt-0.5 block text-[10px] leading-tight text-text-muted">{{ __('From the purchase order') }}</small>@endif</div>

                                <div class="col-span-10 sm:col-span-2 lg:col-auto"><span class="block text-xs font-semibold">{{ __('Line total') }}</span><output class="mt-1 flex h-10 items-center justify-end rounded-lg bg-white px-2 font-mono text-sm dark:bg-zinc-900" data-line-total data-raw-total="{{ $invoicePreview['lines'][$index] ?? '0.0000' }}">{{ number_format((float) ($invoicePreview['lines'][$index] ?? 0), 2) }}</output>@isset($invoicePreview['unitCosts'][$index])<small class="mt-0.5 block text-end text-[10px] leading-tight text-emerald-700 dark:text-emerald-400">{{ __('Net unit cost') }}<span class="block font-mono" dir="ltr">{{ number_format((float) $invoicePreview['unitCosts'][$index], 4) }}</span></small>@endisset</div>
                                <div class="col-span-2 pt-1 text-end lg:col-auto">@can('purchase_invoices.print_labels')<flux:button type="button" size="xs" variant="ghost" icon="printer" title="{{ __('Print barcode labels') }}" aria-label="{{ __('Print barcode labels') }}" x-on:click="window.purchaseLabelWindow = window.open('about:blank', '_blank')" wire:click="printLineLabels({{ $index }})" />@endcan @if(count($lineItems)>1)<flux:button type="button" size="xs" variant="ghost" icon="trash" class="text-rose-600" wire:click="removeLine({{ $index }})" />@endif @error('lineItems.'.$index.'.labels')<small class="text-rose-600">{{ $message }}</small>@enderror</div>
                                @if($lineProduct)<x-purchase-bonus-offer class="lg:col-span-full" />@endif
                            </div>
                            @endforeach
                        </div>
                    </div>

                    <div class="grid gap-2 pt-1 sm:grid-cols-2 lg:grid-cols-3">
                        @foreach (['subtotal' => __('Subtotal'), 'discount' => str_starts_with(app()->getLocale(), 'ar') ? 'إجمالي الخصم' : __('Discount total'), 'charges' => str_starts_with(app()->getLocale(), 'ar') ? 'البنود الإضافية' : __('Additional charges'), 'total' => __('Invoice total')] as $key => $label)
                            <div class="rounded-lg bg-zinc-100 px-4 py-2 text-end dark:bg-zinc-800"><span class="text-xs text-zinc-500">{{ $label }}: </span><output class="font-mono font-bold text-zinc-900 dark:text-white">{{ number_format((float) $invoicePreview[$key], 2) }}</output><span class="ms-1 text-xs text-zinc-400" dir="ltr">{{ $invoiceForm['currency_code'] ?: '—' }}</span></div>
                        @endforeach
                    </div>
                </div>

                @php($ar = str_starts_with(app()->getLocale(), 'ar'))
                <section class="space-y-2 rounded-lg border border-border p-3" data-purchase-charges>
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <flux:heading size="sm">{{ $ar ? 'بنود إضافية على الفاتورة (مشال / نقل / تصحيح يدوي)' : __('Additional invoice charges') }}</flux:heading>
                            <flux:text class="text-xs">{{ $ar ? 'تُضاف على إجمالي الفاتورة وحساب المورد. «إضافة نقدية / تصحيح يدوي» تقبل رقمًا بالسالب للخصم ولا تغيّر تكلفة المخزون.' : __('Added to the invoice total and supplier account. Manual cash correction accepts a negative amount and never changes inventory cost.') }}</flux:text>
                        </div>
                        <flux:button type="button" size="xs" variant="subtle" icon="plus" wire:click="addCharge">{{ $ar ? 'إضافة بند' : __('Add charge') }}</flux:button>
                    </div>
                    @foreach ($invoiceCharges as $chargeIndex => $charge)
                        <div class="grid gap-2 sm:grid-cols-[10rem_8rem_14rem_1fr_auto] sm:items-end" wire:key="invoice-charge-{{ $chargeIndex }}">
                            <flux:select wire:model.live="invoiceCharges.{{ $chargeIndex }}.charge_type" :label="$ar ? 'نوع البند' : __('Charge type')">
                                <flux:select.option value="loading">{{ $ar ? 'مشال (تحميل)' : __('Loading') }}</flux:select.option>
                                <flux:select.option value="unloading">{{ $ar ? 'مشال (تنزيل)' : __('Unloading') }}</flux:select.option>
                                <flux:select.option value="transport">{{ $ar ? 'نقل' : __('Transport') }}</flux:select.option>
                                <flux:select.option value="freight">{{ $ar ? 'شحن' : __('Freight') }}</flux:select.option>
                                <flux:select.option value="manual_adjustment">{{ $ar ? 'إضافة نقدية / تصحيح يدوي' : __('Manual cash correction') }}</flux:select.option>
                                <flux:select.option value="other">{{ $ar ? 'أخرى' : __('Other') }}</flux:select.option>
                            </flux:select>
                            <flux:input wire:model.live.debounce.300ms="invoiceCharges.{{ $chargeIndex }}.amount" type="number" step="0.01" :label="$ar ? 'المبلغ' : __('Amount')" />
                            @if (($charge['charge_type'] ?? '') === 'manual_adjustment')
                                <div class="text-xs text-text-muted">{{ $ar ? 'بدون تعديل تكلفة المخزون' : __('Does not change inventory cost') }}</div>
                            @else
                                <flux:select wire:model="invoiceCharges.{{ $chargeIndex }}.accounting_treatment" :label="$ar ? 'المعالجة' : __('Treatment')">
                                    <flux:select.option value="landed_cost">{{ $ar ? 'توزيع على تكلفة الأصناف' : __('Distribute on item cost') }}</flux:select.option>
                                    <flux:select.option value="period_expense">{{ $ar ? 'بند إضافي بدون تعديل التكلفة' : __('Extra charge, no cost change') }}</flux:select.option>
                                </flux:select>
                            @endif
                            <flux:input wire:model="invoiceCharges.{{ $chargeIndex }}.notes" :label="$ar ? 'ملاحظة' : __('Note')" maxlength="255" />
                            <flux:button type="button" size="xs" variant="ghost" icon="trash" class="text-rose-600" wire:click="removeCharge({{ $chargeIndex }})" />
                        </div>
                        <flux:error name="invoiceCharges.{{ $chargeIndex }}.amount" />
                    @endforeach
                </section>

                <flux:input wire:model="invoiceForm.notes" :label="__('Notes')" />

                @can('purchase_invoices.approve')
                    {{-- Owner-approved: optional supplier payment recorded in the same step as posting. --}}
                    <section class="space-y-3 rounded-lg border border-sky-200 bg-sky-50/60 p-3 dark:border-sky-900 dark:bg-sky-950/30" data-pay-now>
                        <div><flux:heading size="sm">{{ $amendPaymentLocked ? __('Additional new payment (optional)') : __('Pay the supplier now (optional)') }}</flux:heading><flux:text class="text-xs">{{ $amendPaymentLocked ? $amendLockedPaymentSummary : __('Leave empty to add the whole invoice to the supplier account, or enter the amount paid now to deduct it directly from the supplier running balance.') }}</flux:text></div>
                        <div class="grid gap-3 sm:grid-cols-3">
                            <flux:input wire:model.live.debounce.300ms="payNowAmount" type="number" min="0.01" step="0.01" :label="__('Paid now')" :placeholder="__('e.g. :amount', ['amount' => number_format((float) $invoicePreview['total'], 2, '.', '')])" />
                            <flux:select wire:model.live="payNowMethodId" :label="__('Payment method')"><flux:select.option value="">{{ __('Select payment method') }}</flux:select.option>@foreach($payNowMethods as $payMethod)<flux:select.option :value="$payMethod->id">{{ str_starts_with(app()->getLocale(), 'ar') ? $payMethod->name_ar : $payMethod->name_en }}</flux:select.option>@endforeach</flux:select>
                            @if ($payNowRequiredAccountType === 'bank')
                                @if ($payNowBankAccounts->isNotEmpty())
                                    <flux:select wire:model="payNowCashAccountId" :label="$ar ? 'الحساب البنكي المحوَّل منه' : __('Source bank account')"><flux:select.option value="">{{ $ar ? 'اختر الحساب البنكي...' : __('Select bank account') }}</flux:select.option>@foreach($payNowBankAccounts as $bankAccount)<flux:select.option :value="$bankAccount->id">{{ $ar ? $bankAccount->name_ar : ($bankAccount->name_en ?: $bankAccount->name_ar) }}</flux:select.option>@endforeach</flux:select>
                                @else
                                    <div class="rounded-lg border border-amber-200 bg-amber-50/90 px-3 py-2 text-xs text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-100">{{ $ar ? 'لا يوجد حساب بنكي نشط.' : 'No active bank account found.' }} @if(Route::has('treasury.accounts'))<a href="{{ route('treasury.accounts') }}" target="_blank" rel="noopener" class="font-semibold underline">{{ $ar ? 'إضافة من الخزينة والبنوك' : 'Add in Treasury' }}</a>@endif</div>
                                @endif
                            @elseif ($payNowRequiredAccountType === 'wallet')
                                @if ($payNowWalletAccounts->isNotEmpty())
                                    <flux:select wire:model="payNowCashAccountId" :label="$ar ? 'المحفظة الإلكترونية المحوَّل منها' : __('Source electronic wallet')"><flux:select.option value="">{{ $ar ? 'اختر المحفظة الإلكترونية...' : __('Select electronic wallet') }}</flux:select.option>@foreach($payNowWalletAccounts as $walletAccount)<flux:select.option :value="$walletAccount->id">{{ $ar ? $walletAccount->name_ar : ($walletAccount->name_en ?: $walletAccount->name_ar) }}</flux:select.option>@endforeach</flux:select>
                                @else
                                    <div class="rounded-lg border border-amber-200 bg-amber-50/90 px-3 py-2 text-xs text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-100">{{ $ar ? 'لا توجد محفظة إلكترونية نشطة.' : 'No active electronic wallet found.' }} @if(Route::has('treasury.accounts'))<a href="{{ route('treasury.accounts') }}" target="_blank" rel="noopener" class="font-semibold underline">{{ $ar ? 'إضافة من الخزينة والبنوك' : 'Add in Treasury' }}</a>@endif</div>
                                @endif
                            @elseif ($payNowMethodIsCash)
                                <div class="space-y-1.5">
                                    @if($payNowActiveShift !== null)
                                        <div class="rounded-lg border border-sky-200 bg-white/80 px-3 py-2 text-xs text-sky-900 dark:border-sky-800 dark:bg-sky-950/50 dark:text-sky-100">
                                            <span class="font-semibold">{{ str_starts_with(app()->getLocale(), 'ar') ? 'درج النقدية اليومي (POS):' : 'Daily POS drawer:' }}</span>
                                            {{ \App\Support\HumanName::name($payNowActiveShift->cashDrawer) }} ({{ str_starts_with(app()->getLocale(), 'ar') ? 'وردية' : 'Shift' }} #{{ $payNowActiveShift->id }})
                                        </div>
                                        <details class="text-xs">
                                            <summary class="cursor-pointer text-text-muted">{{ str_starts_with(app()->getLocale(), 'ar') ? 'خيار استثنائي: السداد من الخزينة الرئيسية بدل الدرج' : 'Exceptional: use treasury safe instead' }}</summary>
                                            <div class="pt-1.5"><flux:select wire:model="payNowCashAccountId" :label="__('Cash account')"><flux:select.option value="">{{ str_starts_with(app()->getLocale(), 'ar') ? 'تلقائي (درج النقدية اليومي)' : 'Automatic (daily POS drawer)' }}</flux:select.option>@foreach($payNowCashAccounts as $cashAccount)<flux:select.option :value="$cashAccount->id">{{ str_starts_with(app()->getLocale(), 'ar') ? $cashAccount->name_ar : ($cashAccount->name_en ?: $cashAccount->name_ar) }}</flux:select.option>@endforeach</flux:select></div>
                                        </details>
                                    @else
                                        <div class="rounded-lg border border-rose-200 bg-rose-50/90 px-3 py-2 text-xs text-rose-900 dark:border-rose-800 dark:bg-rose-950/40 dark:text-rose-100">
                                            {{ str_starts_with(app()->getLocale(), 'ar') ? 'لا توجد وردية مفتوحة لدرج النقدية اليومي — افتح وردية الـ POS أولًا.' : 'No open daily POS drawer shift — open a POS shift first.' }}
                                            @if(Route::has('pos.shift'))
                                                <a href="{{ route('pos.shift') }}" class="ms-1 font-semibold underline">{{ str_starts_with(app()->getLocale(), 'ar') ? 'فتح الوردية' : 'Open shift' }}</a>
                                            @endif
                                        </div>
                                        <details class="text-xs">
                                            <summary class="cursor-pointer text-text-muted">{{ str_starts_with(app()->getLocale(), 'ar') ? 'خيار استثنائي: السداد من الخزينة الرئيسية بدون وردية' : 'Exceptional: pay from a treasury safe' }}</summary>
                                            <div class="pt-1.5"><flux:select wire:model="payNowCashAccountId" :label="__('Cash account')"><flux:select.option value="">{{ __('Select cash account') }}</flux:select.option>@foreach($payNowCashAccounts as $cashAccount)<flux:select.option :value="$cashAccount->id">{{ str_starts_with(app()->getLocale(), 'ar') ? $cashAccount->name_ar : ($cashAccount->name_en ?: $cashAccount->name_ar) }}</flux:select.option>@endforeach</flux:select></div>
                                        </details>
                                    @endif
                                </div>
                            @endif
                        </div>
                        <flux:error name="payNowAmount" /><flux:error name="payNowMethodId" /><flux:error name="payNowCashAccountId" />
                    </section>
                @endcan
                <flux:error name="approval" />

                <div class="flex flex-wrap items-center justify-end gap-2 border-t border-border pt-3">
                    <flux:text class="me-auto text-xs">{{ $amendingInvoiceId ? __('If any validation fails, the original invoice stays completely unchanged.') : __('Saving posts the invoice immediately: stock increases and the amount is added to the supplier account.') }}</flux:text>
                    <flux:button type="button" variant="subtle" wire:click="$set('showFormModal', false)">{{ __('Cancel') }}</flux:button>
                    <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="saveInvoice"><span wire:loading.remove wire:target="saveInvoice">{{ $amendingInvoiceId ? __('Save changes and repost invoice') : __('Save and post') }}</span><span wire:loading wire:target="saveInvoice">{{ __('Posting...') }}</span></flux:button>
                </div>
            </form>
        </flux:card>
    @endif

    <flux:modal wire:model.self="showSupplierChangeConfirmation" class="md:max-w-lg">
        <div class="space-y-5">
            <flux:heading size="lg">{{ __('Change supplier and refresh purchase prices?') }}</flux:heading>
            <flux:callout variant="info">{{ __('Your entered product lines will be kept. Non-manual purchase prices will refresh to the latest approved price from the new supplier (or the current product cost if this is the first purchase from them).') }}</flux:callout>
            <div class="flex justify-end gap-2">
                <flux:button type="button" variant="subtle" wire:click="cancelSupplierChange">{{ __('Keep current supplier') }}</flux:button>
                <flux:button type="button" variant="primary" wire:click="confirmSupplierChange">{{ __('Change supplier and keep lines') }}</flux:button>
            </div>
        </div>
    </flux:modal>

    @if($showReceiving && $receivingInvoice)
        <flux:card class="space-y-4" aria-label="{{ __('Review received quantities') }}">
            <flux:heading size="xl">{{ __('Approve invoice') }}</flux:heading>
            <p>{{ __('Receiving store') }}: {{ \App\Support\HumanName::name($receivingInvoice->store) }}</p>
            <p class="text-sm text-text-muted">{{ __('Verify accepted quantities before approval. Undistributed stock stays in this receiving store.') }}</p>
            <div class="space-y-4">
                <div class="overflow-x-auto"><table class="data-table w-full"><thead><tr><th>{{ __('Product') }}</th><th>{{ __('Original quantity') }}</th><th>{{ str_starts_with(app()->getLocale(), 'ar') ? 'سعر البيع' : 'Selling price' }}</th><th>{{ str_starts_with(app()->getLocale(), 'ar') ? 'الكمية المستلمة فعليًا' : 'Accepted quantity' }}</th><th>{{ __('Accepted bonus (free)') }}</th></tr></thead><tbody>
                    @foreach($receivingInvoice->lines as $line)
                        <tr wire:key="receiving-line-{{ $line->id }}"><td>{{ \App\Support\HumanName::name($line->product) }}<small class="block" dir="ltr">{{ $line->product?->item_code }}</small></td><td><x-product-quantity :value="bcsub((string) ($line->original_quantity ?? $line->quantity), (string) ($line->original_bonus_quantity ?? $line->bonus_quantity ?? 0), 6)" />@if (bccomp((string) ($line->original_bonus_quantity ?? $line->bonus_quantity ?? 0), '0', 6) > 0)<small class="block text-emerald-700 dark:text-emerald-400">+ <x-product-quantity :value="$line->original_bonus_quantity ?? $line->bonus_quantity" /> {{ __('bonus') }}</small>@endif</td><td><x-money :amount="$line->product?->sale_price" :currency="$receivingInvoice->currency_code" /></td><td class="min-w-32"><flux:input wire:model="receivedQuantities.{{ $line->id }}" type="number" min="0" step="any" inputmode="decimal" :aria-label="__('Accepted quantity')" required /><flux:error name="receivedQuantities.{{ $line->id }}" /></td><td class="min-w-28"><flux:input wire:model="receivedBonusQuantities.{{ $line->id }}" type="number" min="0" step="any" inputmode="decimal" :aria-label="__('Accepted bonus (free)')" /><flux:error name="receivedBonusQuantities.{{ $line->id }}" /></td></tr>
                    @endforeach
                </tbody></table></div>
                <flux:error name="receivedQuantities" />
                <flux:error name="approval" />
                {{-- Owner-approved: optional supplier payment recorded in the same step as the approval. --}}
                <section class="space-y-3 rounded-lg border border-sky-200 bg-sky-50/60 p-3 dark:border-sky-900 dark:bg-sky-950/30" data-pay-now>
                    @php($arRec = str_starts_with(app()->getLocale(), 'ar'))
                    <div><flux:heading size="sm">{{ __('Pay the supplier now (optional)') }}</flux:heading><flux:text class="text-xs">{{ __('Leave empty to add the whole invoice to the supplier account, or enter the amount paid now to deduct it directly from the supplier running balance.') }}</flux:text></div>
                    <div class="grid gap-3 sm:grid-cols-3">
                        <flux:input wire:model.live.debounce.300ms="payNowAmount" type="number" min="0.01" step="0.01" :label="__('Paid now')" :placeholder="__('e.g. :amount', ['amount' => number_format((float) $receivingInvoice->total_amount, 2, '.', '')])" />
                        <flux:select wire:model.live="payNowMethodId" :label="__('Payment method')"><flux:select.option value="">{{ __('Select payment method') }}</flux:select.option>@foreach($payNowMethods as $payMethod)<flux:select.option :value="$payMethod->id">{{ $arRec ? $payMethod->name_ar : $payMethod->name_en }}</flux:select.option>@endforeach</flux:select>
                        @if ($payNowRequiredAccountType === 'bank')
                            @if ($payNowBankAccounts->isNotEmpty())
                                <flux:select wire:model="payNowCashAccountId" :label="$arRec ? 'الحساب البنكي المحوَّل منه' : __('Source bank account')"><flux:select.option value="">{{ $arRec ? 'اختر الحساب البنكي...' : __('Select bank account') }}</flux:select.option>@foreach($payNowBankAccounts as $bankAccount)<flux:select.option :value="$bankAccount->id">{{ $arRec ? $bankAccount->name_ar : ($bankAccount->name_en ?: $bankAccount->name_ar) }}</flux:select.option>@endforeach</flux:select>
                            @else
                                <div class="rounded-lg border border-amber-200 bg-amber-50/90 px-3 py-2 text-xs text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-100">{{ $arRec ? 'لا يوجد حساب بنكي نشط.' : 'No active bank account found.' }} @if(Route::has('treasury.accounts'))<a href="{{ route('treasury.accounts') }}" target="_blank" rel="noopener" class="font-semibold underline">{{ $arRec ? 'إضافة من الخزينة والبنوك' : 'Add in Treasury' }}</a>@endif</div>
                            @endif
                        @elseif ($payNowRequiredAccountType === 'wallet')
                            @if ($payNowWalletAccounts->isNotEmpty())
                                <flux:select wire:model="payNowCashAccountId" :label="$arRec ? 'المحفظة الإلكترونية المحوَّل منها' : __('Source electronic wallet')"><flux:select.option value="">{{ $arRec ? 'اختر المحفظة الإلكترونية...' : __('Select electronic wallet') }}</flux:select.option>@foreach($payNowWalletAccounts as $walletAccount)<flux:select.option :value="$walletAccount->id">{{ $arRec ? $walletAccount->name_ar : ($walletAccount->name_en ?: $walletAccount->name_ar) }}</flux:select.option>@endforeach</flux:select>
                            @else
                                <div class="rounded-lg border border-amber-200 bg-amber-50/90 px-3 py-2 text-xs text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-100">{{ $arRec ? 'لا توجد محفظة إلكترونية نشطة.' : 'No active electronic wallet found.' }} @if(Route::has('treasury.accounts'))<a href="{{ route('treasury.accounts') }}" target="_blank" rel="noopener" class="font-semibold underline">{{ $arRec ? 'إضافة من الخزينة والبنوك' : 'Add in Treasury' }}</a>@endif</div>
                            @endif
                        @elseif ($payNowMethodIsCash)
                            <div class="space-y-1.5">
                                @if($payNowActiveShift !== null)
                                    <div class="rounded-lg border border-sky-200 bg-white/80 px-3 py-2 text-xs text-sky-900 dark:border-sky-800 dark:bg-sky-950/50 dark:text-sky-100">
                                        <span class="font-semibold">{{ $arRec ? 'درج النقدية اليومي (POS):' : 'Daily POS drawer:' }}</span>
                                        {{ \App\Support\HumanName::name($payNowActiveShift->cashDrawer) }} ({{ $arRec ? 'وردية' : 'Shift' }} #{{ $payNowActiveShift->id }})
                                    </div>
                                    <details class="text-xs">
                                        <summary class="cursor-pointer text-text-muted">{{ $arRec ? 'خيار استثنائي: السداد من الخزينة الرئيسية بدل الدرج' : 'Exceptional: use treasury safe instead' }}</summary>
                                        <div class="pt-1.5"><flux:select wire:model="payNowCashAccountId" :label="__('Cash account')"><flux:select.option value="">{{ $arRec ? 'تلقائي (درج النقدية اليومي)' : 'Automatic (daily POS drawer)' }}</flux:select.option>@foreach($payNowCashAccounts as $cashAccount)<flux:select.option :value="$cashAccount->id">{{ $arRec ? $cashAccount->name_ar : ($cashAccount->name_en ?: $cashAccount->name_ar) }}</flux:select.option>@endforeach</flux:select></div>
                                    </details>
                                @else
                                    <div class="rounded-lg border border-rose-200 bg-rose-50/90 px-3 py-2 text-xs text-rose-900 dark:border-rose-800 dark:bg-rose-950/40 dark:text-rose-100">
                                        {{ $arRec ? 'لا توجد وردية مفتوحة لدرج النقدية اليومي — افتح وردية الـ POS أولًا.' : 'No open daily POS drawer shift — open a POS shift first.' }}
                                        @if(Route::has('pos.shift'))
                                            <a href="{{ route('pos.shift') }}" class="ms-1 font-semibold underline">{{ $arRec ? 'فتح الوردية' : 'Open shift' }}</a>
                                        @endif
                                    </div>
                                    <details class="text-xs">
                                        <summary class="cursor-pointer text-text-muted">{{ $arRec ? 'خيار استثنائي: السداد من الخزينة الرئيسية بدون وردية' : 'Exceptional: pay from a treasury safe' }}</summary>
                                        <div class="pt-1.5"><flux:select wire:model="payNowCashAccountId" :label="__('Cash account')"><flux:select.option value="">{{ __('Select cash account') }}</flux:select.option>@foreach($payNowCashAccounts as $cashAccount)<flux:select.option :value="$cashAccount->id">{{ $arRec ? $cashAccount->name_ar : ($cashAccount->name_en ?: $cashAccount->name_ar) }}</flux:select.option>@endforeach</flux:select></div>
                                    </details>
                                @endif
                            </div>
                        @endif
                    </div>
                    <flux:error name="payNowAmount" /><flux:error name="payNowMethodId" /><flux:error name="payNowCashAccountId" />
                    <p x-show="Number($wire.payNowAmount) > 0" x-cloak class="text-sm font-semibold text-sky-900 dark:text-sky-100">{{ __('A supplier payment of') }} <span dir="ltr" class="tabular-nums" x-text="Number($wire.payNowAmount).toFixed(2)"></span> {{ $receivingInvoice->currency_code ?: 'EGP' }} {{ __('will be recorded when you approve.') }}</p>
                </section>
                <div class="flex justify-end gap-2"><flux:button type="button" wire:click="$set('showReceiving', false)" wire:confirm="{{ __('Discard unsaved receiving changes?') }}">{{ __('Cancel') }}</flux:button><flux:button type="button" variant="primary" wire:click="approveInvoice({{ $receivingInvoice->id }})" wire:loading.attr="disabled" wire:target="approveInvoice" wire:confirm="{{ __('Approve this invoice with the accepted quantities?') }}"><span wire:loading.remove wire:target="approveInvoice">{{ __('Approve invoice') }}</span><span wire:loading wire:target="approveInvoice">{{ __('Approving...') }}</span></flux:button></div>
            </div>
        </flux:card>
    @endif

    @if($showDistribution && $distributionInvoice)
        <flux:card class="space-y-4">
            <flux:heading size="xl">{{ __('Saved distribution') }}</flux:heading>
            <flux:callout variant="warning">{{ __('Clear the saved distribution before posting. New stock transfers are disabled.') }}</flux:callout>
            <ul class="list-disc ps-5 text-sm">
                @foreach($distributionInvoice->distributions as $allocation)
                    <li>{{ \App\Support\HumanName::name($allocation->destination) }} · <bdi>{{ $this->formatQuantity($allocation->quantity) }}</bdi></li>
                @endforeach
            </ul>
            <flux:error name="distribution" />
            <div class="flex flex-wrap justify-end gap-2">
                <flux:button type="button" variant="subtle" wire:click="$set('showDistribution', false)">{{ __('Back to invoices') }}</flux:button>
                <flux:button type="button" wire:click="clearDistribution" wire:confirm="{{ __('Clear the saved distribution?') }}" variant="danger">{{ __('Clear distribution') }}</flux:button>
            </div>
        </flux:card>
    @endif

    @if($showQuickProduct)
        <flux:modal wire:model.self="showQuickProduct" class="md:max-w-5xl xl:max-w-6xl">
            <form wire:submit="createQuickProduct" class="space-y-3" novalidate>
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div class="flex items-center gap-2">
                        <flux:heading size="lg">{{ __('Unknown barcode — create Product Card') }}</flux:heading>
                        <x-context-help :title="__('Unknown barcode — create Product Card')" :label="__('Open contextual help')"><p>{{ __('The invoice remains open. Create the complete Phase 1 product card and it will be inserted immediately.') }}</p></x-context-help>
                    </div>
                    <flux:badge color="sky" size="sm">{{ __('Draft invoice preserved') }}</flux:badge>
                </div>

                @if ($errors->has('quickProduct.*'))
                    <flux:callout variant="danger" icon="exclamation-triangle" title="{{ __('Product card could not be created') }}" class="py-2">
                        <ul class="list-disc ps-5 text-sm">@foreach ($errors->get('quickProduct.*') as $messages) @foreach ($messages as $message)<li>{{ $message }}</li>@endforeach @endforeach</ul>
                    </flux:callout>
                @endif

                <fieldset class="rounded-xl border border-border p-3">
                    <legend class="px-1 text-sm font-semibold text-text-primary">{{ __('Identity') }}</legend>
                    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5">
                        <flux:select wire:model.live="quickProduct.barcode_registration_type" :label="__('Barcode registration type')" required>
                            <flux:select.option value="international">{{ __('International barcode') }}</flux:select.option>
                            <flux:select.option value="local">{{ __('Local generated barcode') }}</flux:select.option>
                        </flux:select>
                        @if($quickProduct['barcode_registration_type'] === 'local')
                            <div><span class="text-xs font-semibold">{{ __('Generated local code') }}</span><div class="mt-1 flex h-10 items-center rounded-lg bg-zinc-100 px-3 font-mono text-sm dark:bg-zinc-800" dir="ltr">{{ $this->quickProductLocalPreview() ?: '—' }}</div>@if($previewError = $this->quickProductLocalPreviewError())<p class="mt-1 text-xs font-semibold text-rose-600" role="alert">{{ $previewError }}</p>@else<p class="mt-1 text-xs text-amber-700">{{ __('Preview only. The final immutable code is reserved atomically when the product is created.') }}</p>@endif</div>
                        @else
                            <flux:input wire:model="quickProduct.barcode" :label="__('International barcode')" dir="ltr" required />
                        @endif
                        <flux:input wire:model="quickProduct.model_number" :label="__('Model number')" />
                        <flux:input wire:model="quickProduct.name_ar" :label="__('Arabic product name')" dir="rtl" required />
                        <flux:input wire:model="quickProduct.name_en" :label="__('English product name')" dir="ltr" />
                    </div>
                </fieldset>

                <fieldset class="rounded-xl border border-border p-3">
                    <legend class="px-1 text-sm font-semibold text-text-primary">{{ __('Classification') }}</legend>
                    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5">
                        <flux:select wire:model="quickProduct.category_id" :label="__('Category / subcategory')" required><flux:select.option value="">{{ __('Select category') }}</flux:select.option>@foreach($categories as $category)<flux:select.option value="{{ $category->id }}">{{ $category->code }} · {{ str_starts_with(app()->getLocale(), 'ar') ? ($category->name_ar ?: '—') : ($category->name_en ?: '—') }}</flux:select.option>@endforeach</flux:select>
                        <flux:select wire:model="quickProduct.brand_id" :label="__('Brand')"><flux:select.option value="">{{ __('No brand') }}</flux:select.option>@foreach($brands as $brand)<flux:select.option value="{{ $brand->id }}">{{ $brand->code }} · {{ str_starts_with(app()->getLocale(), 'ar') ? ($brand->name_ar ?: '—') : ($brand->name_en ?: '—') }}</flux:select.option>@endforeach</flux:select>
                        <div><span class="text-xs font-semibold">{{ __('Supplier') }}</span><div class="mt-1 flex h-10 items-center rounded-lg bg-zinc-100 px-3 text-sm dark:bg-zinc-800">{{ \App\Support\HumanName::name($suppliers->firstWhere('id', (int) $invoiceForm['supplier_id'])) }}</div></div>
                        <flux:select wire:model="quickProduct.product_type" :label="__('Product type')" required><flux:select.option value="standard">{{ __('Standard') }}</flux:select.option><flux:select.option value="service">{{ __('Service') }}</flux:select.option><flux:select.option value="composite">{{ __('Composite') }}</flux:select.option></flux:select>
                        <flux:select wire:model="quickProduct.status" :label="__('Status')" required><flux:select.option value="active">{{ __('Active') }}</flux:select.option><flux:select.option value="inactive">{{ __('Inactive') }}</flux:select.option></flux:select>
                    </div>
                </fieldset>

                <fieldset class="rounded-xl border border-border p-3">
                    <legend class="px-1 text-sm font-semibold text-text-primary">{{ __('Commercial fields') }}</legend>
                    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4 lg:items-end">
                        @can('products_categories_brands.cost_view')<flux:input wire:model="quickProduct.average_cost" type="number" min="0" step="0.01" :label="__('Cost price')" />@endcan
                        <flux:input wire:model="quickProduct.sale_price" type="number" min="0.01" step="0.01" :label="__('Base consumer selling price')" required />
                        <flux:checkbox wire:model="quickProduct.open_price" :label="__('Open-price product')" />
                    </div>
                </fieldset>

                <div class="flex flex-wrap justify-end gap-2">
                    <flux:button type="button" variant="subtle" wire:click="closeQuickProduct">{{ __('Cancel') }}</flux:button>
                    <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="createQuickProduct">{{ __('Create and add') }}</flux:button>
                </div>
            </form>
        </flux:modal>
    @endif

    @if ($showTransitionModal)
        <flux:modal wire:model.self="showTransitionModal" class="md:max-w-lg">
            <form wire:submit="executeTransition" class="space-y-5">
                <flux:heading size="lg">{{ $transitionType === 'reverse' ? __('Cancel purchase invoice and reverse its effects') : __(ucfirst($transitionType)).' '.__('purchase invoice') }}</flux:heading>
                <flux:text>{{ $transitionType === 'reverse' ? __('This cancels the approved invoice, reverses its stock receipt, linked pay-now payment, and restores the previous product costs. It cannot be undone here.') : __('A reason is required and will be written to the audit trail.') }}</flux:text>
                <flux:textarea wire:model="transitionReason" :label="__('Reason')" rows="4" required />
                @error('transitionReason') <flux:text class="text-red-600">{{ $message }}</flux:text> @enderror
                <div class="flex justify-end gap-2">
                    <flux:button type="button" variant="subtle" wire:click="$set('showTransitionModal', false)">{{ __('Close') }}</flux:button>
                    <flux:button type="submit" variant="danger">{{ $transitionType === 'reverse' ? __('Confirm invoice reversal') : __('Confirm') }}</flux:button>
                </div>
            </form>
        </flux:modal>
    @endif

    @if ($showPaymentAdjustModal)
        <flux:modal wire:model.self="showPaymentAdjustModal" class="md:max-w-lg">
            <form wire:submit="savePaymentAdjustment" class="space-y-4">
                @php($arAdj = str_starts_with(app()->getLocale(), 'ar'))
                <div>
                    <flux:heading size="lg">{{ __('Edit cash payment only') }} · <span dir="ltr">{{ $paymentAdjustInvoiceNumber }}</span></flux:heading>
                    <flux:text class="mt-1 text-xs">{{ __('Adjusts only the supplier cash payment linked to this invoice without changing items, stock, or costs — works even after goods are sold.') }}</flux:text>
                </div>

                <div class="rounded-lg border border-border bg-zinc-50 px-3 py-2 text-xs dark:bg-zinc-900/60">
                    <div><span class="text-text-muted">{{ __('Invoice total:') }}</span> <strong class="font-mono" dir="ltr">{{ $paymentAdjustInvoiceTotal }} {{ $paymentAdjustCurrency }}</strong></div>
                    <div class="mt-1"><span class="text-text-muted">{{ __('Current linked payment:') }}</span> <strong>{{ $paymentAdjustCurrentSummary ?: __('No immediate payment recorded with this invoice') }}</strong></div>
                </div>

                @if ($paymentAdjustLocked)
                    <flux:callout variant="warning" icon="lock-closed">
                        {{ __('This invoice cash payment was recorded on a closed POS shift and cannot be altered directly so shift reconciliation stays intact. Record a separate supplier payment or account adjustment instead.') }}
                    </flux:callout>
                    <div class="flex justify-end">
                        <flux:button type="button" variant="subtle" wire:click="$set('showPaymentAdjustModal', false)">{{ __('Close') }}</flux:button>
                    </div>
                @else
                    <flux:input wire:model.live.debounce.300ms="paymentAdjustAmount" type="number" min="0" step="0.01" :label="__('New cash amount (enter 0 or leave empty to remove payment)')" placeholder="0.00" />
                    <flux:error name="paymentAdjustAmount" />

                    <div x-show="Number($wire.paymentAdjustAmount) > 0" x-cloak class="space-y-3">
                        <flux:select wire:model.live="paymentAdjustMethodId" :label="__('Payment method')">
                            <flux:select.option value="">{{ __('Select payment method') }}</flux:select.option>
                            @foreach ($payNowMethods as $payMethod)
                                <flux:select.option :value="$payMethod->id">{{ str_starts_with(app()->getLocale(), 'ar') ? $payMethod->name_ar : $payMethod->name_en }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:error name="paymentAdjustMethodId" />

                        @if ($paymentAdjustRequiredAccountType === 'bank')
                            @if ($payNowBankAccounts->isNotEmpty())
                                <flux:select wire:model="paymentAdjustCashAccountId" :label="$arAdj ? 'الحساب البنكي المحوَّل منه' : __('Source bank account')"><flux:select.option value="">{{ $arAdj ? 'اختر الحساب البنكي...' : __('Select bank account') }}</flux:select.option>@foreach($payNowBankAccounts as $bankAccount)<flux:select.option :value="$bankAccount->id">{{ $arAdj ? $bankAccount->name_ar : ($bankAccount->name_en ?: $bankAccount->name_ar) }}</flux:select.option>@endforeach</flux:select>
                            @else
                                <div class="rounded-lg border border-amber-200 bg-amber-50/90 px-3 py-2 text-xs text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-100">{{ $arAdj ? 'لا يوجد حساب بنكي نشط.' : 'No active bank account found.' }} @if(Route::has('treasury.accounts'))<a href="{{ route('treasury.accounts') }}" target="_blank" rel="noopener" class="font-semibold underline">{{ $arAdj ? 'إضافة من الخزينة والبنوك' : 'Add in Treasury' }}</a>@endif</div>
                            @endif
                        @elseif ($paymentAdjustRequiredAccountType === 'wallet')
                            @if ($payNowWalletAccounts->isNotEmpty())
                                <flux:select wire:model="paymentAdjustCashAccountId" :label="$arAdj ? 'المحفظة الإلكترونية المحوَّل منها' : __('Source electronic wallet')"><flux:select.option value="">{{ $arAdj ? 'اختر المحفظة الإلكترونية...' : __('Select electronic wallet') }}</flux:select.option>@foreach($payNowWalletAccounts as $walletAccount)<flux:select.option :value="$walletAccount->id">{{ $arAdj ? $walletAccount->name_ar : ($walletAccount->name_en ?: $walletAccount->name_ar) }}</flux:select.option>@endforeach</flux:select>
                            @else
                                <div class="rounded-lg border border-amber-200 bg-amber-50/90 px-3 py-2 text-xs text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-100">{{ $arAdj ? 'لا توجد محفظة إلكترونية نشطة.' : 'No active electronic wallet found.' }} @if(Route::has('treasury.accounts'))<a href="{{ route('treasury.accounts') }}" target="_blank" rel="noopener" class="font-semibold underline">{{ $arAdj ? 'إضافة من الخزينة والبنوك' : 'Add in Treasury' }}</a>@endif</div>
                            @endif
                        @elseif ($paymentAdjustMethodIsCash)
                            <div class="space-y-1.5">
                                @if ($payNowActiveShift !== null)
                                    <div class="rounded-lg border border-sky-200 bg-sky-50/80 px-3 py-2 text-xs text-sky-900 dark:border-sky-800 dark:bg-sky-950/50 dark:text-sky-100">
                                        <span class="font-semibold">{{ $arAdj ? 'درج النقدية اليومي (POS):' : 'Daily POS drawer:' }}</span>
                                        {{ \App\Support\HumanName::name($payNowActiveShift->cashDrawer) }} ({{ $arAdj ? 'وردية' : 'Shift' }} #{{ $payNowActiveShift->id }})
                                    </div>
                                    <details class="text-xs">
                                        <summary class="cursor-pointer text-text-muted">{{ $arAdj ? 'خيار استثنائي: السداد من الخزينة الرئيسية بدل الدرج' : 'Exceptional: use treasury safe instead' }}</summary>
                                        <div class="pt-1.5">
                                            <flux:select wire:model="paymentAdjustCashAccountId" :label="__('Cash account')">
                                                <flux:select.option value="">{{ $arAdj ? 'تلقائي (درج النقدية اليومي)' : 'Automatic (daily POS drawer)' }}</flux:select.option>
                                                @foreach ($payNowCashAccounts as $cashAccount)
                                                    <flux:select.option :value="$cashAccount->id">{{ $arAdj ? $cashAccount->name_ar : ($cashAccount->name_en ?: $cashAccount->name_ar) }}</flux:select.option>
                                                @endforeach
                                            </flux:select>
                                        </div>
                                    </details>
                                @else
                                    <div class="rounded-lg border border-rose-200 bg-rose-50/90 px-3 py-2 text-xs text-rose-900 dark:border-rose-800 dark:bg-rose-950/40 dark:text-rose-100">
                                        {{ $arAdj ? 'لا توجد وردية مفتوحة لدرج النقدية اليومي — افتح وردية الـ POS أولًا.' : 'No open daily POS drawer shift — open a POS shift first.' }}
                                    </div>
                                    <details class="text-xs">
                                        <summary class="cursor-pointer text-text-muted">{{ $arAdj ? 'خيار استثنائي: السداد من الخزينة الرئيسية بدون وردية' : 'Exceptional: pay from a treasury safe' }}</summary>
                                        <div class="pt-1.5">
                                            <flux:select wire:model="paymentAdjustCashAccountId" :label="__('Cash account')">
                                                <flux:select.option value="">{{ __('Select cash account') }}</flux:select.option>
                                                @foreach ($payNowCashAccounts as $cashAccount)
                                                    <flux:select.option :value="$cashAccount->id">{{ $arAdj ? $cashAccount->name_ar : ($cashAccount->name_en ?: $cashAccount->name_ar) }}</flux:select.option>
                                                @endforeach
                                            </flux:select>
                                        </div>
                                    </details>
                                @endif
                            </div>
                        @endif
                        <flux:error name="paymentAdjustCashAccountId" />
                    </div>

                    <flux:input wire:model="paymentAdjustReason" :label="__('Amendment reason')" :placeholder="__('e.g. Corrected cash amount paid to supplier')" required />
                    <flux:error name="paymentAdjustReason" />
                    <flux:error name="paymentAdjustError" />

                    <div class="flex justify-end gap-2 pt-2">
                        <flux:button type="button" variant="subtle" wire:click="$set('showPaymentAdjustModal', false)">{{ __('Cancel') }}</flux:button>
                        <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="savePaymentAdjustment">{{ __('Save cash payment adjustment') }}</flux:button>
                    </div>
                @endif
            </form>
        </flux:modal>
    @endif

</x-app.page>
