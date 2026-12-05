<?php

declare(strict_types=1);

use App\Modules\Reporting\Queries\DebtsReport;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    #[Url(as: 'tab', except: 'customers')]
    public string $tab = 'customers';

    #[Url(as: 'period', except: '30d')]
    public string $period = '30d';

    #[Url(as: 'from', except: '')]
    public string $fromDate = '';

    #[Url(as: 'to', except: '')]
    public string $toDate = '';

    #[Url(as: 'filter', except: 'indebted')]
    public string $balanceFilter = 'indebted';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'detail', except: null)]
    public ?int $selectedPartyId = null;

    public function mount(): void
    {
        $user = Auth::user();
        $canCustomers = $this->canViewCustomers($user);
        $canSuppliers = $this->canViewSuppliers($user);
        abort_unless($canCustomers || $canSuppliers, 403);

        if ($this->tab === 'customers' && ! $canCustomers) {
            $this->tab = 'suppliers';
        } elseif ($this->tab === 'suppliers' && ! $canSuppliers) {
            $this->tab = 'customers';
        } elseif (! in_array($this->tab, ['customers', 'suppliers'], true)) {
            $this->tab = $canCustomers ? 'customers' : 'suppliers';
        }

        if ($this->period !== 'custom' && $this->fromDate === '' && $this->toDate === '') {
            [$this->fromDate, $this->toDate] = $this->presetDates($this->period);
        }
    }

    public function switchTab(string $tab): void
    {
        $user = Auth::user();
        if ($tab === 'customers' && ! $this->canViewCustomers($user)) {
            return;
        }
        if ($tab === 'suppliers' && ! $this->canViewSuppliers($user)) {
            return;
        }
        if (! in_array($tab, ['customers', 'suppliers'], true)) {
            return;
        }

        $this->tab = $tab;
        $this->selectedPartyId = null;
        $this->resetPage();
    }

    public function applyPeriod(string $preset): void
    {
        $this->period = $preset;
        [$this->fromDate, $this->toDate] = $this->presetDates($preset);
        $this->resetPage();
    }

    public function updatedFromDate(): void
    {
        $this->period = 'custom';
        $this->resetPage();
    }

    public function updatedToDate(): void
    {
        $this->period = 'custom';
        $this->resetPage();
    }

    public function updatedBalanceFilter(): void
    {
        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function setBalanceFilter(string $filter): void
    {
        $this->balanceFilter = $filter;
        $this->resetPage();
    }

    public function selectParty(int $id): void
    {
        $this->selectedPartyId = $this->selectedPartyId === $id ? null : $id;
    }

    public function closeDetail(): void
    {
        $this->selectedPartyId = null;
    }

    /** @return array{0: string, 1: string} */
    private function presetDates(string $preset): array
    {
        return match ($preset) {
            'this_month' => [now()->startOfMonth()->toDateString(), now()->toDateString()],
            '30d' => [now()->subDays(29)->toDateString(), now()->toDateString()],
            'last_month' => [now()->subMonthNoOverflow()->startOfMonth()->toDateString(), now()->subMonthNoOverflow()->endOfMonth()->toDateString()],
            '90d' => [now()->subMonthsNoOverflow(3)->addDay()->toDateString(), now()->toDateString()],
            '180d' => [now()->subMonthsNoOverflow(6)->addDay()->toDateString(), now()->toDateString()],
            'all' => ['', ''],
            default => [$this->fromDate, $this->toDate],
        };
    }

    private function canViewCustomers(mixed $user): bool
    {
        return $user !== null
            && $user->can('customers.view')
            && $user->can('pos_sales.view')
            && $user->can('pos_sales.payment_view');
    }

    private function canViewSuppliers(mixed $user): bool
    {
        return $user !== null
            && ($user->can('suppliers.view') || $user->can('purchase_invoices_supplier_returns.view'));
    }

    /** @return array<string, mixed> */
    public function with(): array
    {
        $user = Auth::user();
        $canCustomers = $this->canViewCustomers($user);
        $canSuppliers = $this->canViewSuppliers($user);
        abort_unless($canCustomers || $canSuppliers, 403);

        $activeTab = $this->tab;
        if ($activeTab === 'customers' && ! $canCustomers) {
            $activeTab = 'suppliers';
        } elseif ($activeTab === 'suppliers' && ! $canSuppliers) {
            $activeTab = 'customers';
        }

        $report = app(DebtsReport::class);
        $from = trim($this->fromDate) !== '' ? trim($this->fromDate) : null;
        $to = trim($this->toDate) !== '' ? trim($this->toDate) : null;

        $customersData = $canCustomers
            ? $report->customersReport(
                $user,
                $from,
                $to,
                $activeTab === 'customers' ? $this->search : '',
                $activeTab === 'customers' ? $this->balanceFilter : 'indebted',
            )
            : null;

        $suppliersData = $canSuppliers
            ? $report->suppliersReport(
                $user,
                $from,
                $to,
                $activeTab === 'suppliers' ? $this->search : '',
                $activeTab === 'suppliers' ? $this->balanceFilter : 'indebted',
            )
            : null;

        $activeData = $activeTab === 'customers' ? $customersData : $suppliersData;
        $allRows = collect($activeData['rows'] ?? []);
        $perPage = 20;
        $currentPage = max(1, (int) $this->getPage());
        $paginatedRows = new LengthAwarePaginator(
            $allRows->forPage($currentPage, $perPage)->values(),
            $allRows->count(),
            $perPage,
            $currentPage,
            [
                'path' => Paginator::resolveCurrentPath(),
                'pageName' => 'page',
            ]
        );

        $selectedDetail = null;
        if ($this->selectedPartyId !== null) {
            $selectedDetail = $activeTab === 'customers'
                ? $report->customerStatement($user, $this->selectedPartyId, $from, $to)
                : $report->supplierStatement($user, $this->selectedPartyId, $from, $to);
        }

        $customersDebt = (string) ($customersData['summary']['total_debt'] ?? '0.0000');
        $suppliersDebt = (string) ($suppliersData['summary']['total_debt'] ?? '0.0000');
        $netPosition = bcsub($customersDebt, $suppliersDebt, 4);

        return [
            'isArabic' => str_starts_with(app()->getLocale(), 'ar'),
            'canCustomers' => $canCustomers,
            'canSuppliers' => $canSuppliers,
            'activeTab' => $activeTab,
            'customersData' => $customersData,
            'suppliersData' => $suppliersData,
            'activeSummary' => $activeData['summary'] ?? [],
            'filteredTotals' => $activeData['filtered_totals'] ?? ['opening_balance' => '0.0000', 'period_charges' => '0.0000', 'period_payments' => '0.0000', 'ending_balance' => '0.0000'],
            'rows' => $paginatedRows,
            'selectedDetail' => $selectedDetail,
            'netPosition' => $netPosition,
            'hasOperationsRoute' => Route::has('feed-store.operations'),
            'hasSupplierHistoryRoute' => Route::has('purchasing.history.suppliers') && $user->can('purchase_invoices_supplier_returns.view'),
            'hasCustomerShowRoute' => Route::has('customers.show') && $user->can('customers.view'),
        ];
    }
}; ?>

@php
    $tr = fn (string $ar, string $en): string => $isArabic ? $ar : $en;
    $money = fn ($value): string => number_format((float) $value, 2);

    $balanceBadge = function (string $amount, string $partyType) use ($tr): array {
        $cmp = bccomp($amount, '0', 4);
        if ($cmp > 0) {
            return $partyType === 'customers'
                ? [$tr('مديون لنا', 'Owes us'), 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300']
                : [$tr('علينا للمورد', 'We owe supplier'), 'bg-rose-100 text-rose-800 dark:bg-rose-950/60 dark:text-rose-300'];
        }
        if ($cmp < 0) {
            return $partyType === 'customers'
                ? [$tr('له رصيد عندنا', 'Customer credit'), 'bg-sky-100 text-sky-800 dark:bg-sky-950/60 dark:text-sky-300']
                : [$tr('لنا رصيد عنده', 'Supplier credit'), 'bg-sky-100 text-sky-800 dark:bg-sky-950/60 dark:text-sky-300'];
        }

        return [$tr('خالص', 'Settled'), 'bg-zinc-100 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300'];
    };

    $entryTypeLabel = fn (string $type): string => match ($type) {
        'sale' => $tr('فاتورة بيع', 'Sales invoice'),
        'sale_payment' => $tr('سداد مع الفاتورة', 'Payment at sale'),
        'return' => $tr('مرتجع مبيعات', 'Sales return'),
        'receipt' => $tr('سند تحصيل من العميل', 'Customer receipt'),
        'adjustment' => $tr('تسوية حساب', 'Account adjustment'),
        'purchase_invoice' => $tr('فاتورة شراء', 'Purchase invoice'),
        'purchase_return' => $tr('مرتجع للمورد', 'Purchase return'),
        'supplier_payment' => $tr('دفعة سداد للمورد', 'Supplier payment'),
        'adjustment_debit' => $tr('إضافة مديونية / رصيد افتتاحي', 'Debit adjustment'),
        'adjustment_credit' => $tr('خصم / دائن للمورد', 'Credit adjustment'),
        default => $type,
    };

    $fromDisplay = trim($fromDate);
    $toDisplay = trim($toDate);
    if ($fromDisplay !== '' && $toDisplay !== '' && $fromDisplay > $toDisplay) {
        [$fromDisplay, $toDisplay] = [$toDisplay, $fromDisplay];
    }
    $periodText = match (true) {
        $fromDisplay === '' && $toDisplay === '' => $tr('منذ بداية الحساب حتى اليوم', 'All time up to today'),
        $fromDisplay !== '' && $toDisplay !== '' => $tr('من ', 'From ').$fromDisplay.$tr(' إلى ', ' to ').$toDisplay,
        $fromDisplay !== '' => $tr('من ', 'From ').$fromDisplay,
        default => $tr('حتى ', 'Up to ').$toDisplay,
    };
@endphp

<x-app.page
    :title="$tr('تقرير مديونيات العملاء والموردين', 'Customer & Supplier Debts Report')"
    :description="$tr('اعرف بسرعة كل اللي لينا عند العملاء واللي علينا للموردين خلال آخر شهر أو آخر 3 شهور أو أي مدة تحددها.', 'Track receivables from customers and payables to suppliers across last month, last 3 months, or any custom date range.')"
    max-width="7xl"
    class="space-y-6"
>
    <x-slot:actions>
        <div class="print:hidden">
            <x-tables.resource-toolbar>
                <span class="inline-flex items-center rounded-lg bg-zinc-100 px-3 py-1.5 text-xs font-semibold text-zinc-700 dark:bg-zinc-800 dark:text-zinc-200">
                    {{ $periodText }}
                </span>
                @if ($hasOperationsRoute && $canCustomers)
                    <flux:button href="{{ route('feed-store.operations', ['operation' => 'customer_receipt']) }}" variant="subtle" icon="banknotes" wire:navigate>
                        {{ $tr('تحصيل / سداد', 'Collections & Payments') }}
                    </flux:button>
                @endif
                <flux:button type="button" variant="primary" icon="printer" onclick="window.print()">
                    {{ $tr('طباعة التقرير', 'Print report') }}
                </flux:button>
            </x-tables.resource-toolbar>
        </div>
    </x-slot:actions>

    {{-- Hero KPI Cards: both sides visible at a glance --}}
    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        @if ($canCustomers && $customersData)
            <flux:card class="border-emerald-500/30 bg-emerald-50/50 p-4 dark:bg-emerald-950/20">
                <div class="flex items-start justify-between gap-2">
                    <div class="text-xs font-semibold text-emerald-800 dark:text-emerald-300">
                        {{ $tr('إجمالي مديونيات العملاء (لنا)', 'Customer Debts (Receivable)') }}
                    </div>
                    @if ($activeTab !== 'customers')
                        <button type="button" wire:click="switchTab('customers')" class="print:hidden text-xs font-semibold text-emerald-700 underline hover:opacity-80 dark:text-emerald-300">
                            {{ $tr('عرض الجدول', 'View') }}
                        </button>
                    @endif
                </div>
                <div class="mt-2 text-2xl font-extrabold tabular-nums text-emerald-700 dark:text-emerald-300" dir="ltr">
                    {{ $money($customersData['summary']['total_debt']) }} <span class="text-xs font-semibold">{{ $tr('ج.م', 'EGP') }}</span>
                </div>
                <div class="mt-1 flex flex-wrap items-center gap-2 text-xs text-text-muted">
                    <span>{{ $tr('عدد المدينين:', 'Indebted:') }} <strong class="tabular-nums text-zinc-900 dark:text-zinc-100">{{ $customersData['summary']['indebted_count'] }}</strong></span>
                    @if ((int) ($customersData['summary']['credit_count'] ?? 0) > 0)
                        <span>·</span>
                        <span>{{ $tr('أرصدة دائنة للعملاء:', 'Credits:') }} <strong class="tabular-nums" dir="ltr">{{ $money($customersData['summary']['total_credit']) }}</strong></span>
                    @endif
                </div>
            </flux:card>
        @endif

        @if ($canSuppliers && $suppliersData)
            <flux:card class="border-rose-500/30 bg-rose-50/50 p-4 dark:bg-rose-950/20">
                <div class="flex items-start justify-between gap-2">
                    <div class="text-xs font-semibold text-rose-800 dark:text-rose-300">
                        {{ $tr('إجمالي مديونيات الموردين (علينا)', 'Supplier Debts (Payable)') }}
                    </div>
                    @if ($activeTab !== 'suppliers')
                        <button type="button" wire:click="switchTab('suppliers')" class="print:hidden text-xs font-semibold text-rose-700 underline hover:opacity-80 dark:text-rose-300">
                            {{ $tr('عرض الجدول', 'View') }}
                        </button>
                    @endif
                </div>
                <div class="mt-2 text-2xl font-extrabold tabular-nums text-rose-700 dark:text-rose-300" dir="ltr">
                    {{ $money($suppliersData['summary']['total_debt']) }} <span class="text-xs font-semibold">{{ $tr('ج.م', 'EGP') }}</span>
                </div>
                <div class="mt-1 flex flex-wrap items-center gap-2 text-xs text-text-muted">
                    <span>{{ $tr('موردون لهم مستحقات:', 'Owed suppliers:') }} <strong class="tabular-nums text-zinc-900 dark:text-zinc-100">{{ $suppliersData['summary']['indebted_count'] }}</strong></span>
                    @if ((int) ($suppliersData['summary']['credit_count'] ?? 0) > 0)
                        <span>·</span>
                        <span>{{ $tr('لنا عند الموردين:', 'Credit:') }} <strong class="tabular-nums" dir="ltr">{{ $money($suppliersData['summary']['total_credit']) }}</strong></span>
                    @endif
                </div>
            </flux:card>
        @endif

        @if ($canCustomers && $canSuppliers)
            @php
                $netCmp = bccomp($netPosition, '0', 4);
                $netPositive = $netCmp >= 0;
            @endphp
            <flux:card class="p-4">
                <div class="text-xs font-semibold text-text-muted">
                    {{ $tr('صافي الموقف المالي (لنا − علينا)', 'Net Position (Receivable − Payable)') }}
                </div>
                <div class="mt-2 text-2xl font-extrabold tabular-nums {{ $netPositive ? 'text-emerald-700 dark:text-emerald-300' : 'text-rose-700 dark:text-rose-300' }}" dir="ltr">
                    {{ $money($netPosition) }} <span class="text-xs font-semibold">{{ $tr('ج.م', 'EGP') }}</span>
                </div>
                <div class="mt-1 text-xs">
                    @if ($netCmp > 0)
                        <span class="inline-flex rounded-full bg-emerald-100 px-2 py-0.5 font-semibold text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300">
                            {{ $tr('صافي لنا في السوق', 'Net in our favor') }}
                        </span>
                    @elseif ($netCmp < 0)
                        <span class="inline-flex rounded-full bg-rose-100 px-2 py-0.5 font-semibold text-rose-800 dark:bg-rose-950/60 dark:text-rose-300">
                            {{ $tr('صافي مستحق علينا للموردين', 'Net payable to suppliers') }}
                        </span>
                    @else
                        <span class="inline-flex rounded-full bg-zinc-100 px-2 py-0.5 font-semibold text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300">
                            {{ $tr('متوازن 0.00', 'Balanced 0.00') }}
                        </span>
                    @endif
                </div>
            </flux:card>
        @endif

        <flux:card class="border-primary/25 bg-primary/5 p-4">
            <div class="text-xs font-semibold text-text-muted">
                {{ $activeTab === 'customers' ? $tr('حركة العملاء خلال الفترة', 'Customer Activity in Period') : $tr('حركة الموردين خلال الفترة', 'Supplier Activity in Period') }}
            </div>
            <div class="mt-2 space-y-1 text-sm">
                <div class="flex items-center justify-between gap-2">
                    <span class="text-xs text-text-muted">{{ $tr('+ مديونية جديدة', '+ New charges') }}</span>
                    <span class="font-bold tabular-nums text-zinc-900 dark:text-zinc-100" dir="ltr">{{ $money($activeSummary['period_charges'] ?? 0) }}</span>
                </div>
                <div class="flex items-center justify-between gap-2">
                    <span class="text-xs text-text-muted">{{ $tr('− سداد ومرتجعات', '− Payments & returns') }}</span>
                    <span class="font-bold tabular-nums text-emerald-700 dark:text-emerald-300" dir="ltr">{{ $money($activeSummary['period_payments'] ?? 0) }}</span>
                </div>
            </div>
            <div class="mt-2 border-t border-zinc-200/70 pt-1.5 text-xs text-text-muted dark:border-zinc-700/70">
                {{ $tr('أول المدة (كل الحسابات):', 'Opening total:') }}
                <strong class="tabular-nums" dir="ltr">{{ $money($activeSummary['opening_total'] ?? 0) }}</strong>
            </div>
        </flux:card>
    </div>

    {{-- Tab Switcher + Quick Period Buttons + Filters --}}
    <flux:card class="print:hidden space-y-4 p-4 sm:p-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            @if ($canCustomers && $canSuppliers)
                <div class="inline-flex rounded-xl bg-zinc-100 p-1 dark:bg-zinc-800/90" role="tablist">
                    <button
                        type="button"
                        role="tab"
                        aria-selected="{{ $activeTab === 'customers' ? 'true' : 'false' }}"
                        wire:click="switchTab('customers')"
                        class="rounded-lg px-4 py-2 text-sm font-bold transition {{ $activeTab === 'customers' ? 'bg-white text-emerald-700 shadow-xs dark:bg-zinc-900 dark:text-emerald-300' : 'text-zinc-600 hover:text-zinc-900 dark:text-zinc-300 dark:hover:text-white' }}"
                    >
                        {{ $tr('مديونيات العملاء', 'Customer Debts') }}
                        <span class="ms-1.5 rounded-full bg-emerald-100 px-2 py-0.5 text-xs font-bold tabular-nums text-emerald-800 dark:bg-emerald-950/70 dark:text-emerald-300">
                            {{ $customersData['summary']['indebted_count'] ?? 0 }}
                        </span>
                    </button>
                    <button
                        type="button"
                        role="tab"
                        aria-selected="{{ $activeTab === 'suppliers' ? 'true' : 'false' }}"
                        wire:click="switchTab('suppliers')"
                        class="rounded-lg px-4 py-2 text-sm font-bold transition {{ $activeTab === 'suppliers' ? 'bg-white text-rose-700 shadow-xs dark:bg-zinc-900 dark:text-rose-300' : 'text-zinc-600 hover:text-zinc-900 dark:text-zinc-300 dark:hover:text-white' }}"
                    >
                        {{ $tr('مديونيات الموردين', 'Supplier Debts') }}
                        <span class="ms-1.5 rounded-full bg-rose-100 px-2 py-0.5 text-xs font-bold tabular-nums text-rose-800 dark:bg-rose-950/70 dark:text-rose-300">
                            {{ $suppliersData['summary']['indebted_count'] ?? 0 }}
                        </span>
                    </button>
                </div>
            @else
                <div class="text-sm font-bold">
                    {{ $activeTab === 'customers' ? $tr('مديونيات العملاء', 'Customer Debts') : $tr('مديونيات الموردين', 'Supplier Debts') }}
                </div>
            @endif

            <div class="flex flex-wrap items-center gap-1.5">
                <span class="text-xs font-semibold text-text-muted">{{ $tr('اختر المدة:', 'Quick period:') }}</span>
                @foreach ([
                    ['30d', $tr('آخر شهر (30 يوماً)', 'Last month (30d)')],
                    ['90d', $tr('آخر 3 شهور', 'Last 3 months')],
                    ['this_month', $tr('هذا الشهر', 'This month')],
                    ['last_month', $tr('الشهر الماضي', 'Last month (cal)')],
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
        </div>

        <div class="grid grid-cols-1 items-end gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <flux:input type="date" wire:model.live="fromDate" :label="$tr('من تاريخ', 'From date')" size="sm" />
            <flux:input type="date" wire:model.live="toDate" :label="$tr('إلى تاريخ', 'To date')" size="sm" />
            <flux:select wire:model.live="balanceFilter" :label="$tr('عرض الحسابات', 'Show accounts')" size="sm">
                <option value="indebted">
                    {{ $activeTab === 'customers' ? $tr('العملاء المديونون فقط (عليهم لنا)', 'Indebted customers only (> 0)') : $tr('الموردون المستحق لهم فقط (علينا لهم)', 'Payable suppliers only (> 0)') }}
                </option>
                <option value="active_in_period">{{ $tr('الذين عليهم حركة أو مديونية في الفترة', 'With period activity or balance') }}</option>
                <option value="nonzero">{{ $tr('أي رصيد غير صفري (مدين أو دائن)', 'Any non-zero balance') }}</option>
                <option value="credit">{{ $tr('أرصدة دائنة فقط', 'Credit balances only (< 0)') }}</option>
                <option value="all">{{ $tr('كل الحسابات', 'All accounts') }}</option>
            </flux:select>
            <flux:input
                wire:model.live.debounce.300ms="search"
                icon="magnifying-glass"
                :label="$tr('بحث', 'Search')"
                :placeholder="$tr('ابحث بالاسم أو الكود أو الموبايل...', 'Search name, code, or phone...')"
                size="sm"
            />
        </div>

        <div class="rounded-lg bg-zinc-50 px-3 py-2 text-xs text-text-muted dark:bg-zinc-900/60">
            {{ $tr(
                'معادلة الحساب: المديونية حتى نهاية المدة = رصيد أول المدة (قبل تاريخ البداية) + إضافات الفترة − سداد ومرتجعات الفترة.',
                'Formula: Ending balance = Opening balance (before start date) + Period charges − Period payments & returns.'
            ) }}
        </div>
    </flux:card>

    {{-- Inline Chronological Statement Panel when user clicks "كشف الحركات" --}}
    @if ($selectedDetail !== null)
        @php
            $detailParty = $selectedDetail['party'];
            $detailEntries = $selectedDetail['entries'];
            $detailPartyName = $isArabic
                ? ($detailParty['name_ar'] ?: $detailParty['name_en'])
                : ($detailParty['name_en'] ?: $detailParty['name_ar']);
        @endphp
        <flux:card class="space-y-4 border-primary/40 p-4 sm:p-5">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <div class="flex flex-wrap items-center gap-2">
                        <h3 class="text-base font-extrabold text-zinc-900 dark:text-white">
                            {{ $tr('كشف حركات الحساب:', 'Account Statement:') }} {{ $detailPartyName }}
                        </h3>
                        <span class="rounded-full bg-zinc-100 px-2.5 py-0.5 text-xs font-mono text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300" dir="ltr">
                            {{ $detailParty['code'] }}
                        </span>
                        @if ($detailParty['phone'] !== '')
                            <span class="text-xs text-text-muted" dir="ltr">{{ $detailParty['phone'] }}</span>
                        @endif
                    </div>
                    <p class="mt-0.5 text-xs text-text-muted">{{ $periodText }}</p>
                </div>

                <div class="print:hidden flex flex-wrap items-center gap-2">
                    @if ($activeTab === 'customers' && $hasCustomerShowRoute)
                        <flux:button href="{{ route('customers.show', $detailParty['id']) }}" size="xs" variant="subtle" icon="user" wire:navigate>
                            {{ $tr('ملف العميل', 'Customer profile') }}
                        </flux:button>
                    @elseif ($activeTab === 'suppliers' && $hasSupplierHistoryRoute)
                        <flux:button href="{{ route('purchasing.history.suppliers', ['supplier_id' => $detailParty['id']]) }}" size="xs" variant="subtle" icon="clock" wire:navigate>
                            {{ $tr('سجل المورد الكامل', 'Full supplier history') }}
                        </flux:button>
                    @endif
                    <flux:button type="button" size="xs" variant="subtle" icon="x-mark" wire:click="closeDetail">
                        {{ $tr('إغلاق الكشف', 'Close') }}
                    </flux:button>
                </div>
            </div>

            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <div class="rounded-lg border border-zinc-200 p-3 dark:border-zinc-800">
                    <div class="text-xs text-text-muted">{{ $tr('رصيد أول المدة', 'Opening balance') }}</div>
                    <div class="mt-1 text-lg font-bold tabular-nums" dir="ltr">{{ $money($selectedDetail['opening_balance']) }}</div>
                </div>
                <div class="rounded-lg border border-zinc-200 p-3 dark:border-zinc-800">
                    <div class="text-xs text-text-muted">{{ $tr('+ إضافات الفترة', '+ Period charges') }}</div>
                    <div class="mt-1 text-lg font-bold tabular-nums" dir="ltr">{{ $money($selectedDetail['period_charges']) }}</div>
                </div>
                <div class="rounded-lg border border-zinc-200 p-3 dark:border-zinc-800">
                    <div class="text-xs text-text-muted">{{ $tr('− سداد ومرتجعات الفترة', '− Period payments') }}</div>
                    <div class="mt-1 text-lg font-bold tabular-nums text-emerald-700 dark:text-emerald-300" dir="ltr">{{ $money($selectedDetail['period_payments']) }}</div>
                </div>
                <div class="rounded-lg border border-primary/30 bg-primary/5 p-3">
                    <div class="text-xs text-text-muted">{{ $tr('المديونية حتى نهاية المدة', 'Ending balance') }}</div>
                    <div class="mt-1 text-lg font-extrabold tabular-nums text-primary" dir="ltr">{{ $money($selectedDetail['ending_balance']) }}</div>
                </div>
            </div>

            @if ((int) ($selectedDetail['truncated_count'] ?? 0) > 0)
                <div class="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800 dark:bg-amber-950/40 dark:text-amber-200">
                    {{ $tr('تم عرض أحدث 250 حركة فقط من أصل ', 'Showing latest 250 movements (omitted earlier ') }}
                    {{ $selectedDetail['truncated_count'] }}
                    {{ $tr(' حركة أقدم.', ' entries).') }}
                </div>
            @endif

            @if ($detailEntries === [])
                <div class="rounded-lg border border-dashed border-zinc-300 p-5 text-center text-sm text-text-muted dark:border-zinc-700">
                    {{ $tr('لا توجد حركات مسجلة داخل هذه المدة. المديونية الظاهرة مرحّلة من رصيد ما قبل المدة المختارة.', 'No movements inside this date range; balance carried forward from opening balance.') }}
                </div>
            @else
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-zinc-200 text-sm dark:divide-zinc-800">
                        <thead class="bg-zinc-50 text-xs font-semibold text-text-muted dark:bg-zinc-900/70">
                            <tr>
                                <th class="px-3 py-2 text-start">{{ $tr('التاريخ', 'Date') }}</th>
                                <th class="px-3 py-2 text-start">{{ $tr('نوع الحركة', 'Movement') }}</th>
                                <th class="px-3 py-2 text-start">{{ $tr('المرجع / ملاحظات', 'Reference / Notes') }}</th>
                                <th class="px-3 py-2 text-end">{{ $tr('إضافة (+) ', 'Debit (+)') }}</th>
                                <th class="px-3 py-2 text-end">{{ $tr('سداد / خصم (−)', 'Credit (−)') }}</th>
                                <th class="px-3 py-2 text-end">{{ $tr('الرصيد بعد الحركة', 'Running balance') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800/80">
                            <tr class="bg-zinc-50/70 text-xs font-semibold text-text-muted dark:bg-zinc-900/40">
                                <td class="px-3 py-2" colspan="5">{{ $tr('رصيد أول المدة المرحّل', 'Opening balance carried forward') }}</td>
                                <td class="px-3 py-2 text-end font-bold tabular-nums" dir="ltr">{{ $money($selectedDetail['opening_balance']) }}</td>
                            </tr>
                            @foreach ($detailEntries as $entry)
                                <tr class="hover:bg-zinc-50/80 dark:hover:bg-zinc-900/40">
                                    <td class="whitespace-nowrap px-3 py-2 text-xs tabular-nums" dir="ltr">{{ $entry['date'] }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 text-xs font-semibold">{{ $entryTypeLabel($entry['type']) }}</td>
                                    <td class="px-3 py-2 text-xs">
                                        <span class="font-mono font-semibold text-zinc-800 dark:text-zinc-200" dir="ltr">{{ $entry['reference'] }}</span>
                                        @if ($entry['notes'] !== '')
                                            <span class="ms-1 text-text-muted">— {{ \Illuminate\Support\Str::limit($entry['notes'], 70) }}</span>
                                        @endif
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2 text-end text-xs font-semibold tabular-nums" dir="ltr">
                                        {{ bccomp($entry['debit'], '0', 4) > 0 ? $money($entry['debit']) : '—' }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2 text-end text-xs font-semibold tabular-nums text-emerald-700 dark:text-emerald-300" dir="ltr">
                                        {{ bccomp($entry['credit'], '0', 4) > 0 ? $money($entry['credit']) : '—' }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2 text-end text-xs font-extrabold tabular-nums" dir="ltr">
                                        {{ $money($entry['running_balance']) }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </flux:card>
    @endif

    {{-- Main Debts Table --}}
    <flux:card class="overflow-hidden p-0">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-zinc-200 px-4 py-3 dark:border-zinc-800">
            <div class="text-sm font-bold">
                {{ $activeTab === 'customers' ? $tr('قائمة مديونيات العملاء', 'Customer Debts List') : $tr('قائمة مديونيات الموردين', 'Supplier Debts List') }}
                <span class="ms-1.5 text-xs font-normal text-text-muted">({{ $rows->total() }} {{ $tr('حساب', 'accounts') }})</span>
            </div>
            <div class="text-xs text-text-muted">
                {{ $tr('مرتب من أعلى مديونية إلى الأقل', 'Sorted highest balance first') }}
            </div>
        </div>

        @if ($rows->isEmpty())
            <div class="p-8 text-center">
                <div class="text-sm font-bold text-zinc-800 dark:text-zinc-200">
                    {{ $tr('لا توجد حسابات مطابقة للفلاتر الحالية.', 'No accounts match your current filters.') }}
                </div>
                <p class="mt-1 text-xs text-text-muted">
                    {{ $tr('جرّب تغيير حالة الرصيد إلى "كل الحسابات" أو توسيع المدة إلى "كل الفترات".', 'Try switching the account filter to "All accounts" or period to "All time".') }}
                </p>
                <div class="print:hidden mt-4 flex flex-wrap justify-center gap-2">
                    @if ($balanceFilter !== 'all')
                        <flux:button type="button" size="xs" variant="subtle" wire:click="setBalanceFilter('all')">
                            {{ $tr('عرض كل الحسابات', 'Show all accounts') }}
                        </flux:button>
                    @endif
                    @if ($period !== 'all')
                        <flux:button type="button" size="xs" variant="primary" wire:click="applyPeriod('all')">
                            {{ $tr('عرض كل الفترات', 'Show all time') }}
                        </flux:button>
                    @endif
                </div>
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-zinc-200 text-sm dark:divide-zinc-800">
                    <thead class="bg-zinc-50 text-xs font-semibold text-text-muted dark:bg-zinc-900/70">
                        <tr>
                            <th class="px-3 py-3 text-start">#</th>
                            <th class="px-3 py-3 text-start">
                                {{ $activeTab === 'customers' ? $tr('العميل', 'Customer') : $tr('المورد', 'Supplier') }}
                            </th>
                            <th class="px-3 py-3 text-end">{{ $tr('أول المدة', 'Opening') }}</th>
                            <th class="px-3 py-3 text-end">{{ $tr('+ إضافات الفترة', '+ Charges') }}</th>
                            <th class="px-3 py-3 text-end">{{ $tr('− سداد ومرتجعات', '− Payments') }}</th>
                            <th class="px-3 py-3 text-end">{{ $tr('المديونية حتى نهاية المدة', 'Ending Balance') }}</th>
                            <th class="px-3 py-3 text-center">{{ $tr('الحالة', 'Status') }}</th>
                            <th class="px-3 py-3 text-center">{{ $tr('آخر حركة', 'Last activity') }}</th>
                            <th class="print:hidden px-3 py-3 text-end">{{ $tr('إجراءات', 'Actions') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800/80">
                        @foreach ($rows as $index => $row)
                            @php
                                $rowName = $isArabic
                                    ? ($row['name_ar'] ?: $row['name_en'])
                                    : ($row['name_en'] ?: $row['name_ar']);
                                [$badgeLabel, $badgeTone] = $balanceBadge($row['ending_balance'], $activeTab);
                                $endingCmp = bccomp($row['ending_balance'], '0', 4);
                                $isSelected = $selectedPartyId === $row['id'];
                                $rowNumber = (($rows->currentPage() - 1) * $rows->perPage()) + $index + 1;
                            @endphp
                            <tr class="{{ $isSelected ? 'bg-primary/5' : 'hover:bg-zinc-50/70 dark:hover:bg-zinc-900/40' }}">
                                <td class="whitespace-nowrap px-3 py-3 text-xs tabular-nums text-text-muted">{{ $rowNumber }}</td>
                                <td class="px-3 py-3">
                                    <div class="font-bold text-zinc-900 dark:text-white">{{ $rowName }}</div>
                                    <div class="mt-0.5 flex flex-wrap items-center gap-2 text-xs text-text-muted">
                                        <span class="font-mono" dir="ltr">{{ $row['code'] }}</span>
                                        @if ($row['phone'] !== '')
                                            <span>·</span>
                                            <span dir="ltr">{{ $row['phone'] }}</span>
                                        @endif
                                    </div>
                                </td>
                                <td class="whitespace-nowrap px-3 py-3 text-end font-medium tabular-nums text-zinc-700 dark:text-zinc-300" dir="ltr">
                                    {{ $money($row['opening_balance']) }}
                                </td>
                                <td class="whitespace-nowrap px-3 py-3 text-end font-semibold tabular-nums text-zinc-900 dark:text-zinc-100" dir="ltr">
                                    {{ $money($row['period_charges']) }}
                                </td>
                                <td class="whitespace-nowrap px-3 py-3 text-end font-semibold tabular-nums text-emerald-700 dark:text-emerald-300" dir="ltr">
                                    {{ $money($row['period_payments']) }}
                                </td>
                                <td class="whitespace-nowrap px-3 py-3 text-end text-base font-extrabold tabular-nums {{ $endingCmp > 0 ? ($activeTab === 'customers' ? 'text-emerald-700 dark:text-emerald-300' : 'text-rose-700 dark:text-rose-300') : 'text-zinc-800 dark:text-zinc-200' }}" dir="ltr">
                                    {{ $money($row['ending_balance']) }}
                                </td>
                                <td class="whitespace-nowrap px-3 py-3 text-center">
                                    <span class="inline-flex rounded-full px-2.5 py-0.5 text-xs font-bold {{ $badgeTone }}">
                                        {{ $badgeLabel }}
                                    </span>
                                </td>
                                <td class="whitespace-nowrap px-3 py-3 text-center text-xs tabular-nums text-text-muted" dir="ltr">
                                    {{ $row['last_activity_date'] ?? '—' }}
                                </td>
                                <td class="print:hidden whitespace-nowrap px-3 py-3 text-end">
                                    <div class="inline-flex items-center gap-1.5">
                                        <flux:button
                                            type="button"
                                            size="xs"
                                            :variant="$isSelected ? 'primary' : 'subtle'"
                                            wire:click="selectParty({{ $row['id'] }})"
                                        >
                                            {{ $isSelected ? $tr('إخفاء الكشف', 'Hide') : $tr('كشف الحركات', 'Statement') }}
                                        </flux:button>
                                        @if ($activeTab === 'customers' && $hasCustomerShowRoute)
                                            <flux:button href="{{ route('customers.show', $row['id']) }}" size="xs" variant="ghost" icon="arrow-top-right-on-square" wire:navigate :title="$tr('ملف العميل', 'Customer profile')" />
                                        @elseif ($activeTab === 'suppliers' && $hasSupplierHistoryRoute)
                                            <flux:button href="{{ route('purchasing.history.suppliers', ['supplier_id' => $row['id']]) }}" size="xs" variant="ghost" icon="arrow-top-right-on-square" wire:navigate :title="$tr('سجل المورد', 'Supplier history')" />
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot class="border-t-2 border-zinc-200 bg-zinc-50/90 font-bold dark:border-zinc-700 dark:bg-zinc-900/70">
                        <tr>
                            <td class="px-3 py-3 text-xs" colspan="2">
                                {{ $tr('إجمالي القائمة الظاهرة (كل الصفحات):', 'Filtered totals (all pages):') }}
                            </td>
                            <td class="whitespace-nowrap px-3 py-3 text-end text-sm tabular-nums" dir="ltr">{{ $money($filteredTotals['opening_balance']) }}</td>
                            <td class="whitespace-nowrap px-3 py-3 text-end text-sm tabular-nums" dir="ltr">{{ $money($filteredTotals['period_charges']) }}</td>
                            <td class="whitespace-nowrap px-3 py-3 text-end text-sm tabular-nums text-emerald-700 dark:text-emerald-300" dir="ltr">{{ $money($filteredTotals['period_payments']) }}</td>
                            <td class="whitespace-nowrap px-3 py-3 text-end text-base font-extrabold tabular-nums text-primary" dir="ltr">{{ $money($filteredTotals['ending_balance']) }}</td>
                            <td colspan="3"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>

            @if ($rows->hasPages())
                <div class="print:hidden border-t border-zinc-200 px-4 py-3 dark:border-zinc-800">
                    {{ $rows->links() }}
                </div>
            @endif
        @endif
    </flux:card>
</x-app.page>
