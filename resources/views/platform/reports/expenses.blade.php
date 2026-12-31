<?php

declare(strict_types=1);

use App\Modules\CashControl\Actions\RecordExpenseAction;
use App\Modules\CashControl\Models\CashAccount;
use App\Modules\CashControl\Models\ExpenseCategory;
use App\Modules\Platform\Models\Company;
use App\Modules\Platform\Models\PaymentMethod;
use App\Modules\Platform\Models\Store;
use App\Modules\Platform\Support\PaymentMethodSemantics;
use App\Modules\Reporting\Queries\ExpensesReport;
use App\Support\UserSafeError;
use Flux\Flux;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    #[Url(as: 'period', except: '30d')]
    public string $period = '30d';

    #[Url(as: 'from', except: '')]
    public string $fromDate = '';

    #[Url(as: 'to', except: '')]
    public string $toDate = '';

    #[Url(as: 'source', except: 'all')]
    public string $source = 'all';

    #[Url(as: 'cat', except: '')]
    public string $categoryKey = '';

    #[Url(as: 'account', except: '')]
    public string $cashAccountId = '';

    #[Url(as: 'user', except: '')]
    public string $userId = '';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'view', except: 'ledger')]
    public string $viewMode = 'ledger';

    public ?string $selectedEntryKey = null;

    public bool $showExpenseModal = false;

    /** @var array{company_id: string, expense_category_id: string, amount: string, date: string, payment_method_id: string, cash_account_id: string, description: string, reference: string} */
    public array $expenseForm = [
        'company_id' => '',
        'expense_category_id' => '',
        'amount' => '',
        'date' => '',
        'payment_method_id' => '',
        'cash_account_id' => '',
        'description' => '',
        'reference' => '',
    ];

    public string $expenseToken = '';

    public bool $showNewCategoryInput = false;

    public string $newCategoryName = '';

    public function mount(): void
    {
        $user = Auth::user();
        abort_unless(
            $user !== null && $user->can('dashboard_reports.view') && $user->can('shifts_cash_movements.view'),
            403
        );

        if ($this->period !== 'custom' && $this->fromDate === '' && $this->toDate === '') {
            [$this->fromDate, $this->toDate] = $this->presetDates($this->period);
        }

        if (! in_array($this->viewMode, ['ledger', 'daily'], true)) {
            $this->viewMode = 'ledger';
        }
    }

    public function applyPeriod(string $preset): void
    {
        $this->period = $preset;
        [$this->fromDate, $this->toDate] = $this->presetDates($preset);
        $this->selectedEntryKey = null;
        $this->resetPage();
    }

    public function updatedFromDate(): void
    {
        $this->period = 'custom';
        $this->selectedEntryKey = null;
        $this->resetPage();
    }

    public function updatedToDate(): void
    {
        $this->period = 'custom';
        $this->selectedEntryKey = null;
        $this->resetPage();
    }

    public function updatedSource(): void
    {
        $this->selectedEntryKey = null;
        $this->resetPage();
    }

    public function setSource(string $source): void
    {
        $this->source = $this->source === $source ? 'all' : $source;
        if ($this->source !== 'expense' && str_starts_with($this->categoryKey, 'cat:')) {
            $this->categoryKey = '';
        }
        $this->selectedEntryKey = null;
        $this->resetPage();
    }

    public function filterByCategory(string $categoryKey): void
    {
        $this->categoryKey = $this->categoryKey === $categoryKey ? '' : $categoryKey;
        $this->selectedEntryKey = null;
        $this->resetPage();
    }

    public function filterByUser(string $userId): void
    {
        $this->userId = $this->userId === $userId ? '' : $userId;
        $this->selectedEntryKey = null;
        $this->resetPage();
    }

    public function updatedCategoryKey(): void
    {
        $this->selectedEntryKey = null;
        $this->resetPage();
    }

    public function updatedCashAccountId(): void
    {
        $this->selectedEntryKey = null;
        $this->resetPage();
    }

    public function updatedExpenseFormCompanyId(): void
    {
        $this->syncExpenseAccountForMethod();
        $this->resetValidation('expenseForm.cash_account_id');
    }

    public function updatedExpenseFormPaymentMethodId(): void
    {
        $this->syncExpenseAccountForMethod();
        $this->resetValidation('expenseForm.cash_account_id');
    }

    private function syncExpenseAccountForMethod(): void
    {
        $method = filled($this->expenseForm['payment_method_id'] ?? '')
            ? PaymentMethod::query()->where('status', 'active')->find((int) $this->expenseForm['payment_method_id'])
            : null;
        $requiredType = PaymentMethodSemantics::requiredCashAccountType($method?->type);
        if ($requiredType === null) {
            $this->expenseForm['cash_account_id'] = '';

            return;
        }
        $user = Auth::user();
        $company = $user ? $this->resolveExpenseCompany($user) : null;
        $currency = strtoupper((string) ($company?->currency_code ?: 'EGP'));
        $accounts = CashAccount::query()
            ->when($company !== null, fn ($q) => $q->where('company_id', $company->id))
            ->where('type', $requiredType)
            ->where('status', 'active')
            ->whereRaw('UPPER(currency_code) = ?', [$currency])
            ->orderBy('id')
            ->get(['id']);
        $this->expenseForm['cash_account_id'] = $accounts->count() === 1 ? (string) $accounts->first()->id : '';
    }

    public function updatedUserId(): void
    {
        $this->selectedEntryKey = null;
        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->selectedEntryKey = null;
        $this->resetPage();
    }

    public function setViewMode(string $mode): void
    {
        if (in_array($mode, ['ledger', 'daily'], true)) {
            $this->viewMode = $mode;
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->source = 'all';
        $this->categoryKey = '';
        $this->cashAccountId = '';
        $this->userId = '';
        $this->search = '';
        $this->selectedEntryKey = null;
        $this->resetPage();
    }

    public function selectEntry(string $entryKey): void
    {
        $this->selectedEntryKey = $this->selectedEntryKey === $entryKey ? null : $entryKey;
    }

    public function closeEntryDetail(): void
    {
        $this->selectedEntryKey = null;
    }

    public function openExpenseModal(): void
    {
        $user = Auth::user();
        abort_unless($user !== null && $user->can('shifts_cash_movements.approve'), 403);
        $this->resetValidation();
        $this->showNewCategoryInput = false;
        $this->newCategoryName = '';

        $visibleCompanyIds = Store::query()->visibleTo($user)->pluck('company_id')->unique()->values();
        $defaultCompany = Company::query()->whereIn('id', $visibleCompanyIds)->where('status', 'active')->orderBy('id')->first();
        $defaultCategory = $defaultCompany
            ? ExpenseCategory::query()->where('company_id', $defaultCompany->id)->where('active', true)->orderBy('id')->first()
            : null;
        $cashMethod = PaymentMethod::query()->where('status', 'active')->orderBy('id')->get()->first(fn (PaymentMethod $m): bool => $m->isCash())
            ?? PaymentMethod::query()->where('status', 'active')->orderBy('id')->first();

        $this->expenseForm = [
            'company_id' => $defaultCompany ? (string) $defaultCompany->id : '',
            'expense_category_id' => $defaultCategory ? (string) $defaultCategory->id : '',
            'amount' => '',
            'date' => now()->toDateString(),
            'payment_method_id' => $cashMethod ? (string) $cashMethod->id : '',
            'cash_account_id' => '',
            'description' => '',
            'reference' => '',
        ];
        $this->expenseToken = (string) Str::uuid();
        $this->showExpenseModal = true;
    }

    public function seedDefaultCategories(): void
    {
        $user = Auth::user();
        abort_unless($user !== null && $user->can('shifts_cash_movements.approve'), 403);
        $company = $this->resolveExpenseCompany($user);
        if (! $company instanceof Company) {
            return;
        }

        $presets = [
            ['RENT', 'إيجار', 'Rent'],
            ['UTILITIES', 'كهرباء ومياه وإنترنت', 'Utilities & Internet'],
            ['SALARIES', 'مرتبات وأجور', 'Salaries & Wages'],
            ['TRANSPORT', 'نقل وشحن ووقود', 'Transport & Fuel'],
            ['MAINTENANCE', 'صيانة وتشغيل', 'Maintenance'],
            ['HOSPITALITY', 'ضيافة ونثريات', 'Hospitality & Petty'],
            ['OTHER', 'مصروفات أخرى', 'Other Expenses'],
        ];

        $firstId = null;
        foreach ($presets as [$code, $nameAr, $nameEn]) {
            $cat = ExpenseCategory::query()->firstOrCreate(
                ['company_id' => $company->id, 'code' => $code],
                ['name_ar' => $nameAr, 'name_en' => $nameEn, 'active' => true]
            );
            $firstId ??= (string) $cat->id;
        }

        if ($this->expenseForm['expense_category_id'] === '' && $firstId !== null) {
            $this->expenseForm['expense_category_id'] = $firstId;
        }

        $isAr = str_starts_with(app()->getLocale(), 'ar');
        Flux::toast($isAr ? 'تمت إضافة بنود المصروفات الجاهزة.' : 'Default expense categories added.', variant: 'success');
    }

    public function createCategory(): void
    {
        $user = Auth::user();
        abort_unless($user !== null && $user->can('shifts_cash_movements.approve'), 403);

        $this->validate([
            'newCategoryName' => 'required|string|min:2|max:120',
        ], attributes: [
            'newCategoryName' => str_starts_with(app()->getLocale(), 'ar') ? 'اسم البند الجديد' : 'Category name',
        ]);

        $company = $this->resolveExpenseCompany($user);
        if (! $company instanceof Company) {
            $this->addError('newCategoryName', __('Company not found.'));

            return;
        }

        $name = trim($this->newCategoryName);
        $code = 'EXP-'.strtoupper(Str::random(6));
        while (ExpenseCategory::query()->where('company_id', $company->id)->where('code', $code)->exists()) {
            $code = 'EXP-'.strtoupper(Str::random(6));
        }

        $cat = ExpenseCategory::query()->create([
            'company_id' => $company->id,
            'code' => $code,
            'name_ar' => $name,
            'name_en' => $name,
            'active' => true,
        ]);

        $this->expenseForm['expense_category_id'] = (string) $cat->id;
        $this->newCategoryName = '';
        $this->showNewCategoryInput = false;

        $isAr = str_starts_with(app()->getLocale(), 'ar');
        Flux::toast($isAr ? 'تمت إضافة البند الجديد واختياره.' : 'Category created and selected.', variant: 'success');
    }

    public function saveExpense(RecordExpenseAction $action): void
    {
        $user = Auth::user();
        abort_unless($user !== null && $user->can('shifts_cash_movements.approve'), 403);
        $isAr = str_starts_with(app()->getLocale(), 'ar');

        $this->validate([
            'expenseForm.company_id' => 'required|integer',
            'expenseForm.expense_category_id' => 'required|integer',
            'expenseForm.amount' => 'required|decimal:0,4|gt:0',
            'expenseForm.date' => 'required|date|before_or_equal:today',
            'expenseForm.payment_method_id' => 'required|integer',
            'expenseForm.description' => 'required|string|min:2|max:500',
            'expenseForm.reference' => 'nullable|string|max:190',
        ], attributes: [
            'expenseForm.company_id' => $isAr ? 'الشركة' : 'Company',
            'expenseForm.expense_category_id' => $isAr ? 'بند المصروف' : 'Category',
            'expenseForm.amount' => $isAr ? 'المبلغ' : 'Amount',
            'expenseForm.date' => $isAr ? 'التاريخ' : 'Date',
            'expenseForm.payment_method_id' => $isAr ? 'طريقة الدفع' : 'Payment method',
            'expenseForm.description' => $isAr ? 'وصف المصروف' : 'Description',
        ]);

        $method = PaymentMethod::query()->where('status', 'active')->findOrFail((int) $this->expenseForm['payment_method_id']);
        $requiredAccountType = PaymentMethodSemantics::requiredCashAccountType((string) $method->type);
        $this->validate([
            'expenseForm.cash_account_id' => $requiredAccountType !== null ? 'required|integer|exists:cash_accounts,id' : 'nullable|integer',
        ], attributes: [
            'expenseForm.cash_account_id' => match ($requiredAccountType) {
                'bank' => $isAr ? 'الحساب البنكي' : 'Bank account',
                'wallet' => $isAr ? 'المحفظة الإلكترونية' : 'Electronic wallet',
                default => $isAr ? 'الخزينة النقدية' : 'Cash account',
            },
        ]);

        try {
            $companyIds = Store::query()->visibleTo($user)->pluck('company_id')->unique();
            $company = Company::query()->whereIn('id', $companyIds)->where('status', 'active')->findOrFail((int) $this->expenseForm['company_id']);
            $category = ExpenseCategory::query()->where('company_id', $company->id)->where('active', true)->findOrFail((int) $this->expenseForm['expense_category_id']);
            $cashAccount = ($method->isCash() || $requiredAccountType !== null) && filled($this->expenseForm['cash_account_id'])
                ? CashAccount::query()->where('company_id', $company->id)->where('status', 'active')->findOrFail((int) $this->expenseForm['cash_account_id'])
                : null;

            $action->execute(
                $user,
                $company,
                $category,
                bcadd((string) $this->expenseForm['amount'], '0', 4),
                trim((string) $this->expenseForm['description']),
                $this->expenseToken !== '' ? $this->expenseToken : (string) Str::uuid(),
                (string) $this->expenseForm['date'],
                $method,
                $cashAccount,
                filled($this->expenseForm['reference']) ? trim((string) $this->expenseForm['reference']) : null,
            );

            $this->showExpenseModal = false;
            $this->expenseToken = (string) Str::uuid();
            Flux::toast($isAr ? 'تم تسجيل المصروف وظهوره في التقرير بنجاح.' : 'Expense recorded successfully.', variant: 'success');
        } catch (\InvalidArgumentException $exception) {
            $this->addError('expenseForm.amount', $exception->getMessage());
        } catch (Throwable $exception) {
            Flux::toast(UserSafeError::message($exception), variant: 'danger');
        }
    }

    private function resolveExpenseCompany(mixed $user): ?Company
    {
        $visibleCompanyIds = Store::query()->visibleTo($user)->pluck('company_id')->unique();
        $requestedId = (int) ($this->expenseForm['company_id'] ?? 0);
        if ($requestedId > 0) {
            $found = Company::query()->whereIn('id', $visibleCompanyIds)->where('status', 'active')->find($requestedId);
            if ($found instanceof Company) {
                return $found;
            }
        }

        return Company::query()->whereIn('id', $visibleCompanyIds)->where('status', 'active')->orderBy('id')->first();
    }

    /** @return array{0: string, 1: string} */
    private function presetDates(string $preset): array
    {
        return match ($preset) {
            'today' => [now()->toDateString(), now()->toDateString()],
            'yesterday' => [now()->subDay()->toDateString(), now()->subDay()->toDateString()],
            '7d' => [now()->subDays(6)->toDateString(), now()->toDateString()],
            'this_month' => [now()->startOfMonth()->toDateString(), now()->toDateString()],
            'last_month' => [now()->subMonthNoOverflow()->startOfMonth()->toDateString(), now()->subMonthNoOverflow()->endOfMonth()->toDateString()],
            '30d' => [now()->subDays(29)->toDateString(), now()->toDateString()],
            '90d' => [now()->subMonthsNoOverflow(3)->addDay()->toDateString(), now()->toDateString()],
            '180d' => [now()->subMonthsNoOverflow(6)->addDay()->toDateString(), now()->toDateString()],
            'all' => ['', ''],
            default => [$this->fromDate, $this->toDate],
        };
    }

    /** @return array<string, mixed> */
    public function with(): array
    {
        $user = Auth::user();
        abort_unless(
            $user !== null && $user->can('dashboard_reports.view') && $user->can('shifts_cash_movements.view'),
            403
        );

        $data = app(ExpensesReport::class)->build($user, [
            'from' => $this->fromDate,
            'to' => $this->toDate,
            'source' => $this->source,
            'category_key' => $this->categoryKey,
            'cash_account_id' => $this->cashAccountId,
            'user_id' => $this->userId,
            'search' => $this->search,
        ]);

        $entriesCollection = collect($data['entries']);
        $perPage = 25;
        $currentPage = max(1, (int) $this->getPage());
        $paginatedEntries = new LengthAwarePaginator(
            $entriesCollection->forPage($currentPage, $perPage)->values(),
            $entriesCollection->count(),
            $perPage,
            $currentPage,
            [
                'path' => Paginator::resolveCurrentPath(),
                'pageName' => 'page',
            ]
        );

        $selectedEntry = $this->selectedEntryKey !== null
            ? $entriesCollection->firstWhere('entry_key', $this->selectedEntryKey)
            : null;

        $paymentMethods = $data['options']['payment_methods'];
        $selectedMethod = $paymentMethods->firstWhere('id', (int) ($this->expenseForm['payment_method_id'] ?? 0));
        $selectedMethodIsCash = $selectedMethod instanceof PaymentMethod ? $selectedMethod->isCash() : false;
        $selectedMethodRequiredAccountType = $selectedMethod instanceof PaymentMethod ? PaymentMethodSemantics::requiredCashAccountType((string) $selectedMethod->type) : null;
        $modalCompany = $this->resolveExpenseCompany($user);
        $drawerResolver = app(\App\Modules\Retail\Support\ActivePosDrawerResolver::class);
        $activeExpenseShift = $modalCompany
            ? $drawerResolver->resolveForCashOperation($user, (int) $modalCompany->id, strtoupper((string) ($modalCompany->currency_code ?: 'EGP')))
            : null;
        $modalCurrency = strtoupper((string) ($modalCompany?->currency_code ?: 'EGP'));
        $modalAccounts = $data['options']['cash_accounts']
            ->where('status', 'active')
            ->when($modalCompany !== null, fn ($c) => $c->where('company_id', $modalCompany->id))
            ->filter(fn ($a) => strtoupper((string) $a->currency_code) === $modalCurrency);
        $modalBankAccounts = $modalAccounts->where('type', 'bank')->values();
        $modalWalletAccounts = $modalAccounts->where('type', 'wallet')->values();

        $hasActiveNarrowing = $this->source !== 'all'
            || $this->categoryKey !== ''
            || $this->cashAccountId !== ''
            || $this->userId !== ''
            || trim($this->search) !== '';

        return [
            'isArabic' => str_starts_with(app()->getLocale(), 'ar'),
            'canRecordExpense' => $user->can('shifts_cash_movements.approve'),
            'sourceTotals' => $data['source_totals'],
            'filteredTotal' => $data['filtered_total'],
            'filteredCount' => $data['filtered_count'],
            'maxEntry' => $data['max_entry'],
            'entries' => $paginatedEntries,
            'byCategory' => $data['by_category'],
            'byChannel' => $data['by_channel'],
            'byUser' => $data['by_user'],
            'byDay' => $data['by_day'],
            'options' => $data['options'],
            'selectedEntry' => $selectedEntry,
            'selectedMethodIsCash' => $selectedMethodIsCash,
            'selectedMethodRequiredAccountType' => $selectedMethodRequiredAccountType,
            'modalBankAccounts' => $modalBankAccounts,
            'modalWalletAccounts' => $modalWalletAccounts,
            'activeExpenseShift' => $activeExpenseShift,
            'hasActiveNarrowing' => $hasActiveNarrowing,
            'hasShiftsHistoryRoute' => Route::has('pos.shifts.history'),
            'hasTreasuryRoute' => Route::has('treasury.accounts'),
            'hasCashFlowsRoute' => Route::has('reports.cash-flows'),
        ];
    }
}; ?>

@php
    $tr = fn (string $ar, string $en): string => $isArabic ? $ar : $en;
    $money = fn ($value): string => number_format((float) $value, 2);

    $sourceMeta = fn (string $src): array => match ($src) {
        'expense' => [
            $tr('مصروف عام مصنّف', 'Categorized expense'),
            'bg-amber-100 text-amber-800 dark:bg-amber-950/60 dark:text-amber-300',
        ],
        'shift_petty' => [
            $tr('نثريات درج الكاشير', 'POS petty expense'),
            'bg-orange-100 text-orange-800 dark:bg-orange-950/60 dark:text-orange-300',
        ],
        default => [
            $src,
            'bg-zinc-100 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300',
        ],
    };

    $fromDisplay = trim($fromDate);
    $toDisplay = trim($toDate);
    if ($fromDisplay !== '' && $toDisplay !== '' && $fromDisplay > $toDisplay) {
        [$fromDisplay, $toDisplay] = [$toDisplay, $fromDisplay];
    }
    $periodText = match (true) {
        $fromDisplay === '' && $toDisplay === '' => $tr('من بداية الشغل حتى اليوم', 'All time up to today'),
        $fromDisplay !== '' && $toDisplay !== '' && $fromDisplay === $toDisplay => $tr('يوم ', 'Date: ').$fromDisplay,
        $fromDisplay !== '' && $toDisplay !== '' => $tr('من ', 'From ').$fromDisplay.$tr(' إلى ', ' to ').$toDisplay,
        $fromDisplay !== '' => $tr('من ', 'From ').$fromDisplay,
        default => $tr('حتى ', 'Up to ').$toDisplay,
    };

    $cashOnlyAccounts = $options['cash_accounts']
        ->where('status', 'active')
        ->where('type', 'cash')
        ->values();
@endphp

<x-app.page
    :title="$tr('تقرير المصروفات بالتفصيل', 'Detailed Expenses Report')"
    :description="$tr('شوف كل جنيه اتصرف في المصروفات التشغيلية والنثريات فقط، ومن أنهي درج كاشير أو خزينة، ومين اللي سجّله — السحب والإيداع النقدي مفصول في تقرير مستقل.', 'Operating expenses and POS drawer petty cash only — cash withdrawals and deposits are tracked separately in the Cash Withdrawals & Deposits report.')"
    max-width="7xl"
    class="space-y-6"
>
    <x-slot:actions>
        <div class="print:hidden">
            <x-tables.resource-toolbar>
                <span class="inline-flex items-center rounded-lg bg-zinc-100 px-3 py-1.5 text-xs font-semibold text-zinc-700 dark:bg-zinc-800 dark:text-zinc-200">
                    {{ $periodText }}
                </span>
                @if ($hasCashFlowsRoute)
                    <flux:button href="{{ route('reports.cash-flows') }}" variant="subtle" icon="arrows-up-down" wire:navigate>
                        {{ $tr('السحب والإيداع النقدي', 'Withdrawals & Deposits') }}
                    </flux:button>
                @endif
                @if ($hasTreasuryRoute)
                    <flux:button href="{{ route('treasury.accounts') }}" variant="subtle" icon="building-library" wire:navigate>
                        {{ $tr('الخزينة والبنوك', 'Treasury') }}
                    </flux:button>
                @endif
                @if ($canRecordExpense)
                    <flux:button type="button" variant="primary" icon="plus" wire:click="openExpenseModal">
                        {{ $tr('+ تسجيل مصروف جديد', '+ Record expense') }}
                    </flux:button>
                @endif
                <flux:button type="button" variant="subtle" icon="printer" onclick="window.print()">
                    {{ $tr('طباعة', 'Print') }}
                </flux:button>
            </x-tables.resource-toolbar>
        </div>
    </x-slot:actions>

    {{-- Top 3 Clickable KPI Cards --}}
    <div class="grid gap-3 sm:grid-cols-3">
        <button
            type="button"
            wire:click="setSource('all')"
            class="text-start transition hover:scale-[1.01] {{ $source === 'all' ? 'ring-2 ring-rose-500 rounded-xl' : '' }}"
        >
            <flux:card class="h-full border-rose-500/35 bg-rose-50/60 p-4 dark:bg-rose-950/25">
                <div class="text-xs font-bold text-rose-800 dark:text-rose-300">
                    {{ $tr('إجمالي كل المصروفات', 'Grand Total Expenses') }}
                </div>
                <div class="mt-2 text-2xl font-extrabold tabular-nums text-rose-700 dark:text-rose-300" dir="ltr">
                    {{ $money($sourceTotals['grand_total']) }} <span class="text-xs font-semibold">{{ $tr('ج.م', 'EGP') }}</span>
                </div>
                <div class="mt-1 flex flex-wrap items-center gap-2 text-xs text-text-muted">
                    <span>{{ $sourceTotals['grand_count'] }} {{ $tr('حركة', 'items') }}</span>
                    <span>·</span>
                    <span>{{ $tr('متوسط يومي:', 'Daily avg:') }} <strong class="tabular-nums" dir="ltr">{{ $money($sourceTotals['daily_average']) }}</strong></span>
                </div>
            </flux:card>
        </button>

        @foreach ([
            ['expense', $tr('مصروفات عامة مصنّفة', 'Categorized expenses'), $tr('إيجار، كهرباء، رواتب، نقل...', 'Rent, utilities, salaries...'), 'amber'],
            ['shift_petty', $tr('نثريات درج الكاشير', 'POS petty cash'), $tr('من الوردية والدرج مباشرة', 'Paid from shift cash drawer'), 'orange'],
        ] as [$srcKey, $srcTitle, $srcHint, $srcColor])
            @php
                $srcData = $sourceTotals[$srcKey] ?? ['total' => '0.0000', 'count' => 0];
                $isActiveCard = $source === $srcKey;
            @endphp
            <button
                type="button"
                wire:click="setSource('{{ $srcKey }}')"
                class="text-start transition hover:scale-[1.01] {{ $isActiveCard ? 'ring-2 ring-primary rounded-xl' : '' }}"
            >
                <flux:card class="h-full p-4 {{ $isActiveCard ? 'bg-primary/5 border-primary/40' : '' }}">
                    <div class="text-xs font-semibold text-text-muted">{{ $srcTitle }}</div>
                    <div class="mt-2 text-xl font-extrabold tabular-nums text-zinc-900 dark:text-white" dir="ltr">
                        {{ $money($srcData['total']) }} <span class="text-xs font-normal text-text-muted">{{ $tr('ج.م', 'EGP') }}</span>
                    </div>
                    <div class="mt-1 flex items-center justify-between gap-2 text-xs text-text-muted">
                        <span>{{ $srcData['count'] }} {{ $tr('حركة', 'items') }}</span>
                        <span class="truncate text-[11px] opacity-80">{{ $srcHint }}</span>
                    </div>
                </flux:card>
            </button>
        @endforeach
    </div>

    {{-- Controls Card (Period Presets + Filters + View Mode) --}}
    <flux:card class="print:hidden space-y-4 p-4 sm:p-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-1.5">
                <span class="text-xs font-bold text-text-muted">{{ $tr('اختر المدة بسرعة:', 'Quick period:') }}</span>
                @foreach ([
                    ['today', $tr('اليوم', 'Today')],
                    ['yesterday', $tr('أمس', 'Yesterday')],
                    ['7d', $tr('آخر 7 أيام', 'Last 7 days')],
                    ['this_month', $tr('هذا الشهر', 'This month')],
                    ['30d', $tr('آخر 30 يوماً', 'Last 30 days')],
                    ['last_month', $tr('الشهر الماضي', 'Last month')],
                    ['90d', $tr('آخر 3 شهور', 'Last 3 months')],
                    ['180d', $tr('آخر 6 شهور', 'Last 6 months')],
                    ['all', $tr('كل الفترات', 'All time')],
                ] as [$presetKey, $presetLabel])
                    <flux:button
                        type="button"
                        size="xs"
                        :variant="$period === $presetKey ? 'primary' : 'subtle'"
                        wire:click="applyPeriod('{{ $presetKey }}')"
                    >
                        {{ $presetLabel }}
                    </flux:button>
                @endforeach
            </div>

            <div class="inline-flex rounded-xl bg-zinc-100 p-1 dark:bg-zinc-800/90">
                <button
                    type="button"
                    wire:click="setViewMode('ledger')"
                    class="rounded-lg px-3 py-1.5 text-xs font-bold transition {{ $viewMode === 'ledger' ? 'bg-white text-primary shadow-xs dark:bg-zinc-900 dark:text-white' : 'text-zinc-600 hover:text-zinc-900 dark:text-zinc-300' }}"
                >
                    {{ $tr('حركة بحركة بالتفصيل', 'Line by line') }}
                </button>
                <button
                    type="button"
                    wire:click="setViewMode('daily')"
                    class="rounded-lg px-3 py-1.5 text-xs font-bold transition {{ $viewMode === 'daily' ? 'bg-white text-primary shadow-xs dark:bg-zinc-900 dark:text-white' : 'text-zinc-600 hover:text-zinc-900 dark:text-zinc-300' }}"
                >
                    {{ $tr('ملخص يوم بيوم', 'Day by day') }}
                </button>
            </div>
        </div>

        <div class="grid grid-cols-1 items-end gap-3 sm:grid-cols-2 lg:grid-cols-6">
            <flux:input type="date" wire:model.live="fromDate" :label="$tr('من تاريخ', 'From date')" size="sm" />
            <flux:input type="date" wire:model.live="toDate" :label="$tr('إلى تاريخ', 'To date')" size="sm" />

            <flux:select wire:model.live="source" :label="$tr('المصدر', 'Source')" size="sm">
                <option value="all">{{ $tr('كل مصادر المصروفات', 'All expense sources') }}</option>
                <option value="expense">{{ $tr('مصروفات عامة مصنّفة', 'Categorized expenses') }}</option>
                <option value="shift_petty">{{ $tr('نثريات درج الكاشير', 'POS drawer petty cash') }}</option>
            </flux:select>

            <flux:select wire:model.live="categoryKey" :label="$tr('البند / النوع', 'Category')" size="sm">
                <option value="">{{ $tr('كل البنود', 'All categories') }}</option>
                @foreach ($options['categories'] as $cat)
                    <option value="cat:{{ $cat->id }}">
                        {{ $isArabic ? $cat->name_ar : ($cat->name_en ?: $cat->name_ar) }}
                    </option>
                @endforeach
                <option value="src:shift_petty">{{ $tr('نثريات درج الكاشير', 'POS Drawer Petty') }}</option>
            </flux:select>

            <flux:select wire:model.live="cashAccountId" :label="$tr('الدرج / الخزينة', 'Drawer / account')" size="sm">
                <option value="">{{ $tr('كل الأدراج والخزائن', 'All drawers & accounts') }}</option>
                @if ($options['cash_drawers']->isNotEmpty())
                    <optgroup label="{{ $tr('أدراج النقدية اليومية (POS)', 'Daily POS cash drawers') }}">
                        @foreach ($options['cash_drawers'] as $drw)
                            <option value="drawer:{{ $drw->id }}">
                                {{ $isArabic ? $drw->name_ar : ($drw->name_en ?: $drw->name_ar) }}
                            </option>
                        @endforeach
                    </optgroup>
                @endif
                @if ($options['cash_accounts']->isNotEmpty())
                    <optgroup label="{{ $tr('الخزائن والبنوك', 'Treasury & banks') }}">
                        @foreach ($options['cash_accounts'] as $acc)
                            <option value="{{ $acc->id }}">
                                {{ $isArabic ? $acc->name_ar : ($acc->name_en ?: $acc->name_ar) }}
                            </option>
                        @endforeach
                    </optgroup>
                @endif
            </flux:select>

            <flux:input
                wire:model.live.debounce.300ms="search"
                icon="magnifying-glass"
                :label="$tr('بحث بالتفاصيل', 'Search')"
                :placeholder="$tr('ابحث في البيان أو المرجع أو اسم الموظف...', 'Description, reference, employee...')"
                size="sm"
            />
        </div>

        <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-zinc-50 px-3 py-2 text-xs text-text-muted dark:bg-zinc-900/60">
            <div>
                {{ $tr(
                    'ملاحظة مهمة: يعرض هذا التقرير المصروفات التشغيلية والنثريات فقط. تم فصل السحب والإيداع النقدي (من الخزينة أو درج الكاشير) في تقرير مستقل، ولا يختلط بالتقرير تحويلات الدرج للخزينة أو سداد فواتير الموردين.',
                    'Note: Shows operating expenses and POS petty cash only. Cash withdrawals and deposits are tracked separately, and safe deposits, transfers, and supplier payments are excluded.'
                ) }}
                @if ($hasCashFlowsRoute)
                    <a href="{{ route('reports.cash-flows') }}" class="ms-1 font-bold text-primary underline" wire:navigate>{{ $tr('فتح تقرير السحب والإيداع النقدي', 'Open Cash Withdrawals & Deposits Report') }}</a>
                @endif
            </div>
            @if ($hasActiveNarrowing)
                <flux:button type="button" size="xs" variant="subtle" icon="x-mark" wire:click="clearFilters">
                    {{ $tr('مسح الفلاتر', 'Clear filters') }}
                </flux:button>
            @endif
        </div>
    </flux:card>

    {{-- Visual Breakdown Cards (By Category, By Channel/Account, By Employee + Max Expense) --}}
    @if ($filteredCount > 0)
        <div class="grid gap-4 lg:grid-cols-3">
            {{-- 1. By Category --}}
            <flux:card class="space-y-3 p-4">
                <div class="flex items-center justify-between gap-2">
                    <h3 class="text-sm font-bold text-zinc-900 dark:text-white">{{ $tr('اتصرفت في إيه؟ (حسب البند)', 'Spent on what? (By Category)') }}</h3>
                    <span class="text-xs text-text-muted">{{ count($byCategory) }} {{ $tr('بند', 'items') }}</span>
                </div>
                <div class="space-y-2.5">
                    @foreach (array_slice($byCategory, 0, 8) as $catRow)
                        @php
                            $catLabel = $isArabic ? $catRow['label_ar'] : ($catRow['label_en'] ?: $catRow['label_ar']);
                            $isCatSelected = $categoryKey === $catRow['key'];
                        @endphp
                        <button
                            type="button"
                            wire:click="filterByCategory('{{ $catRow['key'] }}')"
                            class="block w-full rounded-lg p-1.5 text-start transition {{ $isCatSelected ? 'bg-primary/10 ring-1 ring-primary' : 'hover:bg-zinc-50 dark:hover:bg-zinc-900/50' }}"
                        >
                            <div class="flex items-center justify-between gap-2 text-xs">
                                <span class="truncate font-semibold text-zinc-800 dark:text-zinc-200">{{ $catLabel }}</span>
                                <span class="shrink-0 font-bold tabular-nums" dir="ltr">
                                    {{ $money($catRow['total']) }} <span class="text-[11px] font-normal text-text-muted">({{ $catRow['share_pct'] }}%)</span>
                                </span>
                            </div>
                            <div class="mt-1 h-1.5 w-full overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-800">
                                <div class="h-full rounded-full bg-rose-500" style="width: {{ min(100, max(2, $catRow['share_pct'])) }}%"></div>
                            </div>
                            <div class="mt-0.5 text-[11px] text-text-muted">{{ $catRow['count'] }} {{ $tr('حركة', 'entries') }}</div>
                        </button>
                    @endforeach
                </div>
            </flux:card>

            {{-- 2. By Channel (Where did the money come out of?) --}}
            <flux:card class="space-y-3 p-4">
                <div class="flex items-center justify-between gap-2">
                    <h3 class="text-sm font-bold text-zinc-900 dark:text-white">{{ $tr('الفلوس خرجت منين؟ (الخزينة / الدرج)', 'Paid from where? (Account / Drawer)') }}</h3>
                    <span class="text-xs text-text-muted">{{ count($byChannel) }}</span>
                </div>
                <div class="space-y-2.5">
                    @foreach (array_slice($byChannel, 0, 8) as $chRow)
                        @php
                            $chLabel = $isArabic ? $chRow['label_ar'] : ($chRow['label_en'] ?: $chRow['label_ar']);
                        @endphp
                        <div class="p-1">
                            <div class="flex items-center justify-between gap-2 text-xs">
                                <span class="truncate font-semibold text-zinc-800 dark:text-zinc-200">{{ $chLabel }}</span>
                                <span class="shrink-0 font-bold tabular-nums" dir="ltr">
                                    {{ $money($chRow['total']) }} <span class="text-[11px] font-normal text-text-muted">({{ $chRow['share_pct'] }}%)</span>
                                </span>
                            </div>
                            <div class="mt-1 h-1.5 w-full overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-800">
                                <div class="h-full rounded-full bg-amber-500" style="width: {{ min(100, max(2, $chRow['share_pct'])) }}%"></div>
                            </div>
                            <div class="mt-0.5 text-[11px] text-text-muted">{{ $chRow['count'] }} {{ $tr('حركة', 'entries') }}</div>
                        </div>
                    @endforeach
                </div>
            </flux:card>

            {{-- 3. By Employee + Largest Expense --}}
            <flux:card class="flex flex-col justify-between space-y-4 p-4">
                <div class="space-y-3">
                    <div class="flex items-center justify-between gap-2">
                        <h3 class="text-sm font-bold text-zinc-900 dark:text-white">{{ $tr('مين اللي صرف / سجّل؟', 'Who recorded it? (By Staff)') }}</h3>
                        <span class="text-xs text-text-muted">{{ count($byUser) }}</span>
                    </div>
                    <div class="space-y-2.5">
                        @foreach (array_slice($byUser, 0, 6) as $uRow)
                            @php
                                $isUserSelected = (string) $userId === (string) $uRow['user_id'];
                            @endphp
                            <button
                                type="button"
                                wire:click="filterByUser('{{ $uRow['user_id'] }}')"
                                class="block w-full rounded-lg p-1.5 text-start transition {{ $isUserSelected ? 'bg-primary/10 ring-1 ring-primary' : 'hover:bg-zinc-50 dark:hover:bg-zinc-900/50' }}"
                            >
                                <div class="flex items-center justify-between gap-2 text-xs">
                                    <span class="truncate font-semibold text-zinc-800 dark:text-zinc-200">{{ $uRow['name'] }}</span>
                                    <span class="shrink-0 font-bold tabular-nums" dir="ltr">
                                        {{ $money($uRow['total']) }} <span class="text-[11px] font-normal text-text-muted">({{ $uRow['share_pct'] }}%)</span>
                                    </span>
                                </div>
                                <div class="mt-1 h-1.5 w-full overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-800">
                                    <div class="h-full rounded-full bg-sky-500" style="width: {{ min(100, max(2, $uRow['share_pct'])) }}%"></div>
                                </div>
                                <div class="mt-0.5 text-[11px] text-text-muted">{{ $uRow['count'] }} {{ $tr('حركة', 'entries') }}</div>
                            </button>
                        @endforeach
                    </div>
                </div>

                @if ($maxEntry !== null)
                    <div class="rounded-lg border border-rose-200 bg-rose-50/70 p-3 dark:border-rose-900/50 dark:bg-rose-950/30">
                        <div class="text-[11px] font-bold text-rose-800 dark:text-rose-300">
                            {{ $tr('أكبر مصروف منفرد في القائمة:', 'Largest single expense:') }}
                        </div>
                        <div class="mt-1 flex items-baseline justify-between gap-2">
                            <span class="truncate text-xs font-semibold text-zinc-900 dark:text-white">{{ $maxEntry['description'] }}</span>
                            <span class="shrink-0 text-sm font-extrabold tabular-nums text-rose-700 dark:text-rose-300" dir="ltr">
                                {{ $money($maxEntry['amount']) }}
                            </span>
                        </div>
                        <div class="mt-0.5 text-[11px] text-text-muted" dir="ltr">{{ $maxEntry['date'] }} · {{ $maxEntry['user_name'] }}</div>
                    </div>
                @endif
            </flux:card>
        </div>
    @endif

    {{-- Inline Selected Entry Detail Card --}}
    @if ($selectedEntry !== null)
        @php
            [$selSrcLabel, $selSrcTone] = $sourceMeta($selectedEntry['source']);
            $selCat = $isArabic ? $selectedEntry['category_ar'] : ($selectedEntry['category_en'] ?: $selectedEntry['category_ar']);
            $selChannel = $isArabic ? $selectedEntry['channel_ar'] : ($selectedEntry['channel_en'] ?: $selectedEntry['channel_ar']);
        @endphp
        <flux:card class="space-y-4 border-primary/40 p-4 sm:p-5">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="space-y-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="inline-flex rounded-full px-2.5 py-0.5 text-xs font-bold {{ $selSrcTone }}">{{ $selSrcLabel }}</span>
                        <h3 class="text-base font-extrabold text-zinc-900 dark:text-white">{{ $selCat }}</h3>
                    </div>
                    <p class="text-xs text-text-muted" dir="ltr">{{ $selectedEntry['timestamp'] }}</p>
                </div>

                <div class="print:hidden flex flex-wrap items-center gap-2">
                    @if ($selectedEntry['shift_id'] !== null && $hasShiftsHistoryRoute)
                        <flux:button href="{{ route('pos.shifts.history', ['shift' => $selectedEntry['shift_id']]) }}" size="xs" variant="subtle" icon="clock" wire:navigate>
                            {{ $tr('عرض الوردية #', 'View Shift #') }}{{ $selectedEntry['shift_id'] }}
                        </flux:button>
                    @endif
                    <flux:button type="button" size="xs" variant="subtle" icon="x-mark" wire:click="closeEntryDetail">
                        {{ $tr('إغلاق التفاصيل', 'Close') }}
                    </flux:button>
                </div>
            </div>

            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <div class="rounded-lg border border-rose-200 bg-rose-50/50 p-3 dark:border-rose-900/50 dark:bg-rose-950/20">
                    <div class="text-xs text-text-muted">{{ $tr('المبلغ المصروف', 'Amount') }}</div>
                    <div class="mt-1 text-xl font-extrabold tabular-nums text-rose-700 dark:text-rose-300" dir="ltr">
                        {{ $money($selectedEntry['amount']) }} {{ $tr('ج.م', 'EGP') }}
                    </div>
                </div>
                <div class="rounded-lg border border-zinc-200 p-3 dark:border-zinc-800">
                    <div class="text-xs text-text-muted">{{ $tr('خرج من / القناة', 'Paid from / Channel') }}</div>
                    <div class="mt-1 text-sm font-bold">{{ $selChannel }}</div>
                    @if ($selectedEntry['payment_method_ar'] !== null)
                        <div class="mt-0.5 text-xs text-text-muted">{{ $isArabic ? $selectedEntry['payment_method_ar'] : ($selectedEntry['payment_method_en'] ?: $selectedEntry['payment_method_ar']) }}</div>
                    @endif
                </div>
                <div class="rounded-lg border border-zinc-200 p-3 dark:border-zinc-800">
                    <div class="text-xs text-text-muted">{{ $tr('المسجّل / المعتمد', 'Recorded / Approved by') }}</div>
                    <div class="mt-1 text-sm font-bold">{{ $selectedEntry['user_name'] }}</div>
                    @if ($selectedEntry['approver_name'] !== null)
                        <div class="mt-0.5 text-xs text-text-muted">{{ $tr('اعتماد:', 'Approved:') }} {{ $selectedEntry['approver_name'] }}</div>
                    @endif
                </div>
                <div class="rounded-lg border border-zinc-200 p-3 dark:border-zinc-800">
                    <div class="text-xs text-text-muted">{{ $tr('رقم المرجع / الإيصال', 'Reference') }}</div>
                    <div class="mt-1 font-mono text-sm font-bold" dir="ltr">{{ $selectedEntry['reference'] !== '' ? $selectedEntry['reference'] : '—' }}</div>
                </div>
            </div>

            <div class="rounded-lg bg-zinc-50 p-3 text-sm text-zinc-800 dark:bg-zinc-900/60 dark:text-zinc-200">
                <div class="mb-1 text-xs font-bold text-text-muted">{{ $tr('البيان والسبب الكامل:', 'Full description / reason:') }}</div>
                <div>{{ $selectedEntry['description'] }}</div>
            </div>
        </flux:card>
    @endif

    {{-- Main Table Card: Detailed Ledger OR Day-by-Day Summary --}}
    <flux:card class="overflow-hidden p-0">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-zinc-200 px-4 py-3 dark:border-zinc-800">
            <div class="text-sm font-bold">
                {{ $viewMode === 'daily' ? $tr('ملخص المصروفات يوم بيوم', 'Day-by-Day Expenses Summary') : $tr('سجل المصروفات بالتفصيل', 'Detailed Expenses Ledger') }}
                <span class="ms-1.5 text-xs font-normal text-text-muted">({{ $filteredCount }} {{ $tr('حركة', 'entries') }} · <span class="font-bold tabular-nums text-rose-700 dark:text-rose-300" dir="ltr">{{ $money($filteredTotal) }} {{ $tr('ج.م', 'EGP') }}</span>)</span>
            </div>
            <div class="text-xs text-text-muted">
                {{ $tr('مرتب من الأحدث إلى الأقدم', 'Newest first') }}
            </div>
        </div>

        @if ($filteredCount === 0)
            <div class="p-8 text-center">
                <div class="text-sm font-bold text-zinc-800 dark:text-zinc-200">
                    {{ $tr('لا توجد أي مصروفات مسجلة في هذه المدة أو حسب الفلاتر المختارة.', 'No expenses found in this period or matching filters.') }}
                </div>
                <p class="mt-1 text-xs text-text-muted">
                    {{ $tr('تقدر توسّع المدة لـ "كل الفترات" أو تسجّل مصروف جديد الآن مباشرة من الزرار اللي تحت.', 'Expand the period to "All time", clear filters, or record a new expense right now.') }}
                </p>
                <div class="print:hidden mt-4 flex flex-wrap justify-center gap-2">
                    @if ($hasActiveNarrowing)
                        <flux:button type="button" size="xs" variant="subtle" wire:click="clearFilters">
                            {{ $tr('مسح الفلاتر', 'Clear filters') }}
                        </flux:button>
                    @endif
                    @if ($period !== 'all')
                        <flux:button type="button" size="xs" variant="subtle" wire:click="applyPeriod('all')">
                            {{ $tr('عرض كل الفترات', 'Show all time') }}
                        </flux:button>
                    @endif
                    @if ($canRecordExpense)
                        <flux:button type="button" size="xs" variant="primary" icon="plus" wire:click="openExpenseModal">
                            {{ $tr('+ تسجيل مصروف جديد', '+ Record expense') }}
                        </flux:button>
                    @endif
                </div>
            </div>
        @elseif ($viewMode === 'daily')
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-zinc-200 text-sm dark:divide-zinc-800">
                    <thead class="bg-zinc-50 text-xs font-semibold text-text-muted dark:bg-zinc-900/70">
                        <tr>
                            <th class="px-3 py-3 text-start">{{ $tr('التاريخ', 'Date') }}</th>
                            <th class="px-3 py-3 text-center">{{ $tr('عدد الحركات', 'Count') }}</th>
                            <th class="px-3 py-3 text-end">{{ $tr('مصروفات عامة', 'Categorized') }}</th>
                            <th class="px-3 py-3 text-end">{{ $tr('نثريات الدرج', 'POS petty') }}</th>
                            <th class="px-3 py-3 text-end">{{ $tr('إجمالي اليوم', 'Day Total') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800/80">
                        @foreach ($byDay as $dayRow)
                            <tr class="hover:bg-zinc-50/70 dark:hover:bg-zinc-900/40">
                                <td class="whitespace-nowrap px-3 py-3 font-bold tabular-nums" dir="ltr">{{ $dayRow['date'] }}</td>
                                <td class="whitespace-nowrap px-3 py-3 text-center text-xs font-semibold tabular-nums">{{ $dayRow['count'] }}</td>
                                <td class="whitespace-nowrap px-3 py-3 text-end text-xs tabular-nums" dir="ltr">{{ bccomp($dayRow['expense'], '0', 4) > 0 ? $money($dayRow['expense']) : '—' }}</td>
                                <td class="whitespace-nowrap px-3 py-3 text-end text-xs tabular-nums" dir="ltr">{{ bccomp($dayRow['shift_petty'], '0', 4) > 0 ? $money($dayRow['shift_petty']) : '—' }}</td>
                                <td class="whitespace-nowrap px-3 py-3 text-end font-extrabold tabular-nums text-rose-700 dark:text-rose-300" dir="ltr">{{ $money($dayRow['total']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot class="border-t-2 border-zinc-200 bg-zinc-50/90 font-bold dark:border-zinc-700 dark:bg-zinc-900/70">
                        <tr>
                            <td class="px-3 py-3 text-xs">{{ $tr('إجمالي الأيام كلها:', 'Grand Total:') }}</td>
                            <td class="px-3 py-3 text-center text-xs tabular-nums">{{ $filteredCount }}</td>
                            <td class="px-3 py-3" colspan="2"></td>
                            <td class="whitespace-nowrap px-3 py-3 text-end text-base font-extrabold tabular-nums text-rose-700 dark:text-rose-300" dir="ltr">
                                {{ $money($filteredTotal) }}
                            </td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-zinc-200 text-sm dark:divide-zinc-800">
                    <thead class="bg-zinc-50 text-xs font-semibold text-text-muted dark:bg-zinc-900/70">
                        <tr>
                            <th class="px-3 py-3 text-start">#</th>
                            <th class="px-3 py-3 text-start">{{ $tr('التاريخ والوقت', 'Date & Time') }}</th>
                            <th class="px-3 py-3 text-start">{{ $tr('المصدر', 'Source') }}</th>
                            <th class="px-3 py-3 text-start">{{ $tr('البند', 'Category') }}</th>
                            <th class="px-3 py-3 text-start">{{ $tr('البيان / اتصرف في إيه', 'Description') }}</th>
                            <th class="px-3 py-3 text-start">{{ $tr('خرج من (الخزينة / الدرج)', 'Account / Drawer') }}</th>
                            <th class="px-3 py-3 text-start">{{ $tr('الموظف', 'Recorded by') }}</th>
                            <th class="px-3 py-3 text-end">{{ $tr('المبلغ', 'Amount') }}</th>
                            <th class="print:hidden px-3 py-3 text-end">{{ $tr('تفاصيل', 'Details') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800/80">
                        @foreach ($entries as $idx => $entry)
                            @php
                                [$srcLabel, $srcTone] = $sourceMeta($entry['source']);
                                $catText = $isArabic ? $entry['category_ar'] : ($entry['category_en'] ?: $entry['category_ar']);
                                $channelText = $isArabic ? $entry['channel_ar'] : ($entry['channel_en'] ?: $entry['channel_ar']);
                                $rowNum = (($entries->currentPage() - 1) * $entries->perPage()) + $idx + 1;
                                $isSelected = $selectedEntryKey === $entry['entry_key'];
                            @endphp
                            <tr class="{{ $isSelected ? 'bg-primary/5' : 'hover:bg-zinc-50/70 dark:hover:bg-zinc-900/40' }}">
                                <td class="whitespace-nowrap px-3 py-3 text-xs tabular-nums text-text-muted">{{ $rowNum }}</td>
                                <td class="whitespace-nowrap px-3 py-3">
                                    <div class="text-xs font-bold tabular-nums" dir="ltr">{{ $entry['date'] }}</div>
                                    <div class="text-[11px] tabular-nums text-text-muted" dir="ltr">{{ $entry['time_display'] }}</div>
                                </td>
                                <td class="whitespace-nowrap px-3 py-3">
                                    <span class="inline-flex rounded-full px-2 py-0.5 text-[11px] font-bold {{ $srcTone }}">
                                        {{ $srcLabel }}
                                    </span>
                                </td>
                                <td class="whitespace-nowrap px-3 py-3 text-xs font-bold text-zinc-900 dark:text-white">
                                    {{ $catText }}
                                </td>
                                <td class="max-w-xs px-3 py-3 text-xs text-zinc-700 dark:text-zinc-300">
                                    <div class="font-medium">{{ \Illuminate\Support\Str::limit($entry['description'], 80) }}</div>
                                    @if ($entry['reference'] !== '')
                                        <div class="mt-0.5 font-mono text-[11px] text-text-muted" dir="ltr">{{ $tr('مرجع:', 'Ref:') }} {{ $entry['reference'] }}</div>
                                    @endif
                                </td>
                                <td class="whitespace-nowrap px-3 py-3 text-xs">
                                    <div class="font-semibold text-zinc-800 dark:text-zinc-200">{{ $channelText }}</div>
                                    @if ($entry['shift_id'] !== null)
                                        <div class="text-[11px] text-text-muted">{{ $tr('وردية #', 'Shift #') }}{{ $entry['shift_id'] }}</div>
                                    @endif
                                </td>
                                <td class="whitespace-nowrap px-3 py-3 text-xs font-medium text-zinc-700 dark:text-zinc-300">
                                    {{ $entry['user_name'] }}
                                </td>
                                <td class="whitespace-nowrap px-3 py-3 text-end text-sm font-extrabold tabular-nums text-rose-700 dark:text-rose-300" dir="ltr">
                                    {{ $money($entry['amount']) }}
                                </td>
                                <td class="print:hidden whitespace-nowrap px-3 py-3 text-end">
                                    <flux:button
                                        type="button"
                                        size="xs"
                                        :variant="$isSelected ? 'primary' : 'subtle'"
                                        wire:click="selectEntry('{{ $entry['entry_key'] }}')"
                                    >
                                        {{ $isSelected ? $tr('إخفاء', 'Hide') : $tr('التفاصيل', 'View') }}
                                    </flux:button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot class="border-t-2 border-zinc-200 bg-zinc-50/90 font-bold dark:border-zinc-700 dark:bg-zinc-900/70">
                        <tr>
                            <td class="px-3 py-3 text-xs" colspan="7">
                                {{ $tr('إجمالي كل المصروفات الظاهرة (كل الصفحات):', 'Filtered Total (all pages):') }}
                            </td>
                            <td class="whitespace-nowrap px-3 py-3 text-end text-base font-extrabold tabular-nums text-rose-700 dark:text-rose-300" dir="ltr">
                                {{ $money($filteredTotal) }}
                            </td>
                            <td class="print:hidden"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>

            @if ($entries->hasPages())
                <div class="print:hidden border-t border-zinc-200 px-4 py-3 dark:border-zinc-800">
                    {{ $entries->links() }}
                </div>
            @endif
        @endif
    </flux:card>

    {{-- Quick Idiot-Proof Record Expense Modal --}}
    @if ($canRecordExpense)
        <flux:modal wire:model="showExpenseModal" class="max-w-lg">
            <form wire:submit="saveExpense" class="space-y-4">
                <div>
                    <flux:heading size="lg">{{ $tr('تسجيل مصروف جديد', 'Record a new expense') }}</flux:heading>
                    <p class="mt-1 text-xs text-text-muted">
                        {{ $tr('سجّل المصروف ببساطة وهيتخصم تلقائياً من درج النقدية اليومي (وردية الـ POS المفتوحة) وهيظهر فوراً في التقرير.', 'Record an expense easily — cash expenses deduct automatically from your daily POS cash drawer and appear immediately in this report.') }}
                    </p>
                </div>

                @if (count($options['companies']) > 1)
                    <flux:select wire:model.live="expenseForm.company_id" :label="$tr('الشركة', 'Company')">
                        @foreach ($options['companies'] as $comp)
                            <option value="{{ $comp->id }}">{{ $isArabic ? $comp->name_ar : ($comp->name_en ?: $comp->name_ar) }}</option>
                        @endforeach
                    </flux:select>
                @endif

                <div class="space-y-2">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <label class="text-xs font-semibold text-zinc-700 dark:text-zinc-200">{{ $tr('بند المصروف (نوعه)', 'Expense category') }}</label>
                        <div class="flex items-center gap-2">
                            @if ($options['categories']->isEmpty())
                                <flux:button type="button" size="xs" variant="subtle" wire:click="seedDefaultCategories">
                                    {{ $tr('+ إضافة بنود جاهزة (إيجار/كهرباء/رواتب)', '+ Add default categories') }}
                                </flux:button>
                            @endif
                            <button
                                type="button"
                                wire:click="$toggle('showNewCategoryInput')"
                                class="text-xs font-semibold text-primary underline hover:opacity-80"
                            >
                                {{ $tr('+ بند جديد', '+ New category') }}
                            </button>
                        </div>
                    </div>

                    @if ($showNewCategoryInput)
                        <div class="flex items-start gap-2 rounded-lg border border-zinc-200 bg-zinc-50 p-2.5 dark:border-zinc-800 dark:bg-zinc-900/60">
                            <div class="flex-1">
                                <flux:input wire:model="newCategoryName" :placeholder="$tr('اكتب اسم البند الجديد (مثلاً: بنزين أو عمولة)...', 'New category name...')" size="sm" />
                                @error('newCategoryName')
                                    <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                                @enderror
                            </div>
                            <flux:button type="button" size="sm" variant="primary" wire:click="createCategory">
                                {{ $tr('حفظ البند', 'Add') }}
                            </flux:button>
                        </div>
                    @endif

                    <flux:select wire:model="expenseForm.expense_category_id">
                        <option value="">{{ $tr('اختر بند المصروف...', 'Choose category...') }}</option>
                        @foreach ($options['categories'] as $cat)
                            <option value="{{ $cat->id }}">{{ $isArabic ? $cat->name_ar : ($cat->name_en ?: $cat->name_ar) }}</option>
                        @endforeach
                    </flux:select>
                    @error('expenseForm.expense_category_id')
                        <p class="text-xs text-rose-600">{{ $message }}</p>
                    @enderror
                </div>

                <div class="grid gap-3 sm:grid-cols-2">
                    <flux:input type="number" step="0.01" min="0.01" wire:model="expenseForm.amount" :label="$tr('المبلغ (ج.م)', 'Amount (EGP)')" placeholder="0.00" />
                    <flux:input type="date" wire:model="expenseForm.date" :label="$tr('تاريخ المصروف', 'Expense date')" />
                </div>

                <div class="grid gap-3 sm:grid-cols-2">
                    <flux:select wire:model.live="expenseForm.payment_method_id" :label="$tr('اتدفع إزاي؟', 'Payment method')">
                        <option value="">{{ $tr('اختر طريقة الدفع...', 'Select payment method...') }}</option>
                        @foreach ($options['payment_methods'] as $pm)
                            <option value="{{ $pm->id }}">{{ $isArabic ? $pm->name_ar : ($pm->name_en ?: $pm->name_ar) }}</option>
                        @endforeach
                    </flux:select>

                    @if ($selectedMethodIsCash)
                        @if ($activeExpenseShift !== null)
                            <div class="space-y-1.5">
                                <div class="rounded-xl border border-amber-200 bg-amber-50/80 px-3 py-2 text-xs text-amber-900 dark:border-amber-800/70 dark:bg-amber-950/30 dark:text-amber-200">
                                    <p class="font-semibold">{{ $tr('درج النقدية اليومي (POS)', 'Daily POS cash drawer') }}</p>
                                    <p class="mt-0.5">{{ $tr('سيُخصم تلقائيًا من درج الوردية المفتوحة:', 'Paid automatically from open POS shift drawer:') }} <strong>{{ $isArabic ? ($activeExpenseShift->cashDrawer?->name_ar ?: '—') : ($activeExpenseShift->cashDrawer?->name_en ?: $activeExpenseShift->cashDrawer?->name_ar ?: '—') }}</strong> (#{{ $activeExpenseShift->id }})</p>
                                </div>
                                <details class="rounded-lg border border-dashed border-border px-3 py-1.5 text-xs">
                                    <summary class="cursor-pointer text-text-muted">{{ $tr('خيار استثنائي: الصرف من الخزينة الرئيسية بدل الدرج', 'Exceptional: pay from a treasury safe instead') }}</summary>
                                    <div class="pt-2">
                                        <flux:select wire:model="expenseForm.cash_account_id" :label="$tr('حساب الخزينة (اختياري)', 'Treasury safe (optional)')">
                                            <option value="">{{ $tr('تلقائي (درج النقدية اليومي)', 'Automatic (daily POS drawer)') }}</option>
                                            @foreach ($cashOnlyAccounts as $cashAcc)
                                                <option value="{{ $cashAcc->id }}">{{ $isArabic ? $cashAcc->name_ar : ($cashAcc->name_en ?: $cashAcc->name_ar) }}</option>
                                            @endforeach
                                        </flux:select>
                                    </div>
                                </details>
                            </div>
                        @else
                            <div class="space-y-1.5">
                                <div class="rounded-xl border border-rose-200 bg-rose-50/80 px-3 py-2 text-xs text-rose-900 dark:border-rose-800/70 dark:bg-rose-950/30 dark:text-rose-200">
                                    <p class="font-semibold">{{ $tr('لا توجد وردية مفتوحة لدرج النقدية اليومي', 'No open daily cash drawer shift') }}</p>
                                    <p class="mt-0.5">{{ $tr('افتح وردية الـ POS أولًا ليتم خصم المصروف من الدرج اليومي.', 'Open a POS shift first to deduct from the daily drawer.') }}</p>
                                    @if (Route::has('pos.shift'))
                                        <a href="{{ route('pos.shift') }}" class="mt-1 inline-block font-semibold underline">{{ $tr('الانتقال لفتح وردية الدرج الآن', 'Open POS shift') }}</a>
                                    @endif
                                </div>
                                <details class="rounded-lg border border-dashed border-border px-3 py-1.5 text-xs">
                                    <summary class="cursor-pointer text-text-muted">{{ $tr('خيار استثنائي: الصرف من الخزينة الرئيسية بدون وردية', 'Exceptional: pay from a treasury safe instead') }}</summary>
                                    <div class="pt-2">
                                        <flux:select wire:model="expenseForm.cash_account_id" :label="$tr('اختر الخزينة الرئيسية', 'Select treasury safe')">
                                            <option value="">{{ $tr('اختر الخزينة النقدية...', 'Select cash account...') }}</option>
                                            @foreach ($cashOnlyAccounts as $cashAcc)
                                                <option value="{{ $cashAcc->id }}">{{ $isArabic ? $cashAcc->name_ar : ($cashAcc->name_en ?: $cashAcc->name_ar) }}</option>
                                            @endforeach
                                        </flux:select>
                                    </div>
                                </details>
                            </div>
                        @endif
                    @elseif ($selectedMethodRequiredAccountType === 'bank')
                        <div>
                            @if ($modalBankAccounts->isNotEmpty())
                                <flux:select wire:model="expenseForm.cash_account_id" :label="$tr('الحساب البنكي المحوَّل منه', 'Source bank account')">
                                    <option value="">{{ $tr('اختر الحساب البنكي...', 'Select bank account...') }}</option>
                                    @foreach ($modalBankAccounts as $bankAcc)
                                        <option value="{{ $bankAcc->id }}">{{ $isArabic ? $bankAcc->name_ar : ($bankAcc->name_en ?: $bankAcc->name_ar) }}</option>
                                    @endforeach
                                </flux:select>
                            @else
                                <div class="rounded-xl border border-amber-200 bg-amber-50/80 px-3 py-2 text-xs text-amber-900 dark:border-amber-800/70 dark:bg-amber-950/30 dark:text-amber-200">
                                    {{ $tr('لا يوجد حساب بنكي نشط.', 'No active bank account found.') }}
                                    @if (Route::has('treasury.accounts'))
                                        <a href="{{ route('treasury.accounts') }}" target="_blank" rel="noopener" class="font-semibold underline">{{ $tr('إضافة من الخزينة والبنوك', 'Add in Treasury & Banks') }}</a>
                                    @endif
                                </div>
                            @endif
                            @error('expenseForm.cash_account_id')
                                <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                            @enderror
                        </div>
                    @elseif ($selectedMethodRequiredAccountType === 'wallet')
                        <div>
                            @if ($modalWalletAccounts->isNotEmpty())
                                <flux:select wire:model="expenseForm.cash_account_id" :label="$tr('المحفظة الإلكترونية المحوَّل منها', 'Source electronic wallet')">
                                    <option value="">{{ $tr('اختر المحفظة الإلكترونية...', 'Select electronic wallet...') }}</option>
                                    @foreach ($modalWalletAccounts as $walletAcc)
                                        <option value="{{ $walletAcc->id }}">{{ $isArabic ? $walletAcc->name_ar : ($walletAcc->name_en ?: $walletAcc->name_ar) }}</option>
                                    @endforeach
                                </flux:select>
                            @else
                                <div class="rounded-xl border border-amber-200 bg-amber-50/80 px-3 py-2 text-xs text-amber-900 dark:border-amber-800/70 dark:bg-amber-950/30 dark:text-amber-200">
                                    {{ $tr('لا توجد محفظة إلكترونية نشطة.', 'No active electronic wallet found.') }}
                                    @if (Route::has('treasury.accounts'))
                                        <a href="{{ route('treasury.accounts') }}" target="_blank" rel="noopener" class="font-semibold underline">{{ $tr('إضافة من الخزينة والبنوك', 'Add in Treasury & Banks') }}</a>
                                    @endif
                                </div>
                            @endif
                            @error('expenseForm.cash_account_id')
                                <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                            @enderror
                        </div>
                    @endif
                </div>

                <flux:input wire:model="expenseForm.description" :label="$tr('البيان (اتصرف في إيه بالظبط؟)', 'Description')" :placeholder="$tr('مثلاً: فاتورة كهرباء شهر نوفمبر أو إيجار المخزن', 'e.g. November electricity bill')" />
                <flux:input wire:model="expenseForm.reference" :label="$tr('رقم الإيصال / المرجع (اختياري)', 'Reference (optional)')" :placeholder="$tr('مثلاً: INV-502', 'e.g. INV-502')" />

                <div class="flex justify-end gap-2 pt-2">
                    <flux:button type="button" variant="subtle" wire:click="$set('showExpenseModal', false)">
                        {{ $tr('إلغاء', 'Cancel') }}
                    </flux:button>
                    <flux:button type="submit" variant="primary" icon="check">
                        {{ $tr('حفظ المصروف الآن', 'Save expense') }}
                    </flux:button>
                </div>
            </form>
        </flux:modal>
    @endif
</x-app.page>
