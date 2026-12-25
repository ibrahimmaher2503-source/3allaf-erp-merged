<?php

declare(strict_types=1);

use App\Modules\Reporting\Queries\CashFlowsReport;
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

    #[Url(as: 'period', except: '30d')]
    public string $period = '30d';

    #[Url(as: 'from', except: '')]
    public string $fromDate = '';

    #[Url(as: 'to', except: '')]
    public string $toDate = '';

    #[Url(as: 'direction', except: 'all')]
    public string $direction = 'all';

    #[Url(as: 'source', except: 'all')]
    public string $source = 'all';

    #[Url(as: 'account', except: '')]
    public string $cashAccountId = '';

    #[Url(as: 'user', except: '')]
    public string $userId = '';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'view', except: 'ledger')]
    public string $viewMode = 'ledger';

    public ?string $selectedEntryKey = null;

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

    public function updatedDirection(): void
    {
        $this->selectedEntryKey = null;
        $this->resetPage();
    }

    public function setDirection(string $direction): void
    {
        if (! in_array($direction, ['all', 'deposit', 'withdrawal'], true)) {
            return;
        }
        $this->direction = $this->direction === $direction ? 'all' : $direction;
        if ($this->direction === 'deposit' && in_array($this->source, ['treasury_withdrawal', 'shift_cash_out'], true)) {
            $this->source = 'all';
        }
        if ($this->direction === 'withdrawal' && in_array($this->source, ['treasury_deposit', 'shift_cash_in'], true)) {
            $this->source = 'all';
        }
        $this->selectedEntryKey = null;
        $this->resetPage();
    }

    public function updatedSource(): void
    {
        if (in_array($this->source, ['treasury_deposit', 'shift_cash_in'], true)) {
            $this->direction = 'deposit';
        } elseif (in_array($this->source, ['treasury_withdrawal', 'shift_cash_out'], true)) {
            $this->direction = 'withdrawal';
        }
        $this->selectedEntryKey = null;
        $this->resetPage();
    }

    public function filterByUser(string $userId): void
    {
        $this->userId = $this->userId === $userId ? '' : $userId;
        $this->selectedEntryKey = null;
        $this->resetPage();
    }

    public function updatedCashAccountId(): void
    {
        $this->selectedEntryKey = null;
        $this->resetPage();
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
        $this->direction = 'all';
        $this->source = 'all';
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

        $data = app(CashFlowsReport::class)->build($user, [
            'from' => $this->fromDate,
            'to' => $this->toDate,
            'direction' => $this->direction,
            'source' => $this->source,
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

        $hasActiveNarrowing = $this->direction !== 'all'
            || $this->source !== 'all'
            || $this->cashAccountId !== ''
            || $this->userId !== ''
            || trim($this->search) !== '';

        return [
            'isArabic' => str_starts_with(app()->getLocale(), 'ar'),
            'totals' => $data['totals'],
            'filteredDeposits' => $data['filtered_deposits'],
            'filteredWithdrawals' => $data['filtered_withdrawals'],
            'filteredNet' => $data['filtered_net'],
            'filteredCount' => $data['filtered_count'],
            'entries' => $paginatedEntries,
            'byChannel' => $data['by_channel'],
            'byUser' => $data['by_user'],
            'byDay' => $data['by_day'],
            'options' => $data['options'],
            'selectedEntry' => $selectedEntry,
            'hasActiveNarrowing' => $hasActiveNarrowing,
            'hasExpensesRoute' => Route::has('reports.expenses'),
            'hasShiftsHistoryRoute' => Route::has('pos.shifts.history'),
            'hasTreasuryRoute' => Route::has('treasury.accounts'),
        ];
    }
}; ?>

@php
    $tr = fn (string $ar, string $en): string => $isArabic ? $ar : $en;
    $money = fn ($value): string => number_format((float) $value, 2);
    $signedMoney = function ($value) use ($money): string {
        $cmp = bccomp((string) $value, '0', 4);
        $abs = ltrim(bcadd((string) $value, '0', 4), '-');
        if ($cmp > 0) {
            return '+'.$money($abs);
        }
        if ($cmp < 0) {
            return '−'.$money($abs);
        }

        return $money('0');
    };

    $sourceMeta = fn (string $src): array => match ($src) {
        'treasury_deposit' => [
            $tr('إيداع في الخزينة', 'Treasury deposit'),
            'bg-emerald-100 text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300',
        ],
        'shift_cash_in' => [
            $tr('إيداع في درج الكاشير', 'POS cash in'),
            'bg-teal-100 text-teal-800 dark:bg-teal-950/60 dark:text-teal-300',
        ],
        'treasury_withdrawal' => [
            $tr('سحب من الخزينة', 'Treasury withdrawal'),
            'bg-rose-100 text-rose-800 dark:bg-rose-950/60 dark:text-rose-300',
        ],
        'shift_cash_out' => [
            $tr('سحب من درج الكاشير', 'POS cash out'),
            'bg-purple-100 text-purple-800 dark:bg-purple-950/60 dark:text-purple-300',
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

    $netIsPositive = bccomp((string) $totals['net_flow'], '0', 4) >= 0;
    $filteredNetPositive = bccomp((string) $filteredNet, '0', 4) >= 0;
@endphp

<x-app.page
    :title="$tr('تقرير السحب والإيداع النقدي', 'Cash Withdrawals & Deposits Report')"
    :description="$tr('تتبع السحوبات والإيداعات النقدية المباشرة في الخزائن والبنوك وأدراج الكاشير (POS) بشكل منفصل تمامًا عن المصروفات التشغيلية.', 'Track manual cash deposits and withdrawals across treasury accounts and POS drawers completely separate from operating expenses.')"
    max-width="7xl"
    class="space-y-6"
>
    <x-slot:actions>
        <div class="print:hidden">
            <x-tables.resource-toolbar>
                <span class="inline-flex items-center rounded-lg bg-zinc-100 px-3 py-1.5 text-xs font-semibold text-zinc-700 dark:bg-zinc-800 dark:text-zinc-200">
                    {{ $periodText }}
                </span>
                @if ($hasExpensesRoute)
                    <flux:button href="{{ route('reports.expenses') }}" variant="subtle" icon="receipt-percent" wire:navigate>
                        {{ $tr('تقرير المصروفات بالتفصيل', 'Expenses report') }}
                    </flux:button>
                @endif
                @if ($hasTreasuryRoute)
                    <flux:button href="{{ route('treasury.accounts') }}" variant="subtle" icon="building-library" wire:navigate>
                        {{ $tr('الخزينة والبنوك', 'Treasury') }}
                    </flux:button>
                @endif
                <flux:button type="button" variant="subtle" icon="printer" onclick="window.print()">
                    {{ $tr('طباعة', 'Print') }}
                </flux:button>
            </x-tables.resource-toolbar>
        </div>
    </x-slot:actions>

    {{-- Top 5 Clickable KPI Cards --}}
    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
        <button
            type="button"
            wire:click="setDirection('deposit')"
            class="text-start transition hover:scale-[1.01] {{ $direction === 'deposit' ? 'ring-2 ring-emerald-500 rounded-xl' : '' }}"
        >
            <flux:card class="h-full border-emerald-500/35 bg-emerald-50/60 p-4 dark:bg-emerald-950/25">
                <div class="text-xs font-bold text-emerald-800 dark:text-emerald-300">
                    {{ $tr('إجمالي الإيداعات النقدية (+)', 'Total Deposits (+)') }}
                </div>
                <div class="mt-2 text-2xl font-extrabold tabular-nums text-emerald-700 dark:text-emerald-300" dir="ltr">
                    +{{ $money($totals['total_deposits']) }} <span class="text-xs font-semibold">{{ $tr('ج.م', 'EGP') }}</span>
                </div>
                <div class="mt-1 text-xs text-text-muted">
                    {{ $totals['deposit_count'] }} {{ $tr('حركة إيداع', 'deposits') }}
                </div>
            </flux:card>
        </button>

        <button
            type="button"
            wire:click="setDirection('withdrawal')"
            class="text-start transition hover:scale-[1.01] {{ $direction === 'withdrawal' ? 'ring-2 ring-rose-500 rounded-xl' : '' }}"
        >
            <flux:card class="h-full border-rose-500/35 bg-rose-50/60 p-4 dark:bg-rose-950/25">
                <div class="text-xs font-bold text-rose-800 dark:text-rose-300">
                    {{ $tr('إجمالي السحوبات النقدية (−)', 'Total Withdrawals (−)') }}
                </div>
                <div class="mt-2 text-2xl font-extrabold tabular-nums text-rose-700 dark:text-rose-300" dir="ltr">
                    {{ bccomp((string) $totals['total_withdrawals'], '0', 4) > 0 ? '−' : '' }}{{ $money($totals['total_withdrawals']) }} <span class="text-xs font-semibold">{{ $tr('ج.م', 'EGP') }}</span>
                </div>
                <div class="mt-1 text-xs text-text-muted">
                    {{ $totals['withdrawal_count'] }} {{ $tr('حركة سحب', 'withdrawals') }}
                </div>
            </flux:card>
        </button>

        <button
            type="button"
            wire:click="setDirection('all')"
            class="text-start transition hover:scale-[1.01] {{ $direction === 'all' ? 'ring-2 ring-primary rounded-xl' : '' }}"
        >
            <flux:card class="h-full p-4 {{ $netIsPositive ? 'border-emerald-300/60 bg-white dark:bg-zinc-900' : 'border-rose-300/60 bg-white dark:bg-zinc-900' }}">
                <div class="text-xs font-bold text-text-muted">
                    {{ $tr('صافي السحب والإيداع', 'Net Cash Flow') }}
                </div>
                <div class="mt-2 text-2xl font-extrabold tabular-nums {{ $netIsPositive ? 'text-emerald-700 dark:text-emerald-300' : 'text-rose-700 dark:text-rose-300' }}" dir="ltr">
                    {{ $signedMoney($totals['net_flow']) }} <span class="text-xs font-semibold">{{ $tr('ج.م', 'EGP') }}</span>
                </div>
                <div class="mt-1 text-xs text-text-muted">
                    {{ $totals['total_count'] }} {{ $tr('إجمالي الحركات', 'total entries') }}
                </div>
            </flux:card>
        </button>

        <flux:card class="h-full p-4">
            <div class="text-xs font-semibold text-text-muted">{{ $tr('الخزينة والبنوك', 'Treasury & Banks') }}</div>
            <div class="mt-2 space-y-1 text-xs">
                <div class="flex items-center justify-between gap-2">
                    <span class="text-text-muted">{{ $tr('إيداع (+)', 'Deposits') }}</span>
                    <span class="font-bold tabular-nums text-emerald-700 dark:text-emerald-300" dir="ltr">+{{ $money($totals['treasury_deposit']['total']) }}</span>
                </div>
                <div class="flex items-center justify-between gap-2">
                    <span class="text-text-muted">{{ $tr('سحب (−)', 'Withdrawals') }}</span>
                    <span class="font-bold tabular-nums text-rose-700 dark:text-rose-300" dir="ltr">{{ bccomp((string) $totals['treasury_withdrawal']['total'], '0', 4) > 0 ? '−' : '' }}{{ $money($totals['treasury_withdrawal']['total']) }}</span>
                </div>
            </div>
            <div class="mt-1.5 text-[11px] text-text-muted">
                {{ $totals['treasury_deposit']['count'] + $totals['treasury_withdrawal']['count'] }} {{ $tr('حركة', 'entries') }}
            </div>
        </flux:card>

        <flux:card class="h-full p-4">
            <div class="text-xs font-semibold text-text-muted">{{ $tr('درج الكاشير (POS)', 'POS Cash Drawer') }}</div>
            <div class="mt-2 space-y-1 text-xs">
                <div class="flex items-center justify-between gap-2">
                    <span class="text-text-muted">{{ $tr('إيداع (+)', 'Cash in') }}</span>
                    <span class="font-bold tabular-nums text-emerald-700 dark:text-emerald-300" dir="ltr">+{{ $money($totals['shift_cash_in']['total']) }}</span>
                </div>
                <div class="flex items-center justify-between gap-2">
                    <span class="text-text-muted">{{ $tr('سحب (−)', 'Cash out') }}</span>
                    <span class="font-bold tabular-nums text-rose-700 dark:text-rose-300" dir="ltr">{{ bccomp((string) $totals['shift_cash_out']['total'], '0', 4) > 0 ? '−' : '' }}{{ $money($totals['shift_cash_out']['total']) }}</span>
                </div>
            </div>
            <div class="mt-1.5 text-[11px] text-text-muted">
                {{ $totals['shift_cash_in']['count'] + $totals['shift_cash_out']['count'] }} {{ $tr('حركة', 'entries') }}
            </div>
        </flux:card>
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

        <div class="grid grid-cols-1 items-end gap-3 sm:grid-cols-2 lg:grid-cols-3">
            <flux:input type="date" wire:model.live="fromDate" :label="$tr('من تاريخ', 'From date')" size="sm" />
            <flux:input type="date" wire:model.live="toDate" :label="$tr('إلى تاريخ', 'To date')" size="sm" />

            <flux:select wire:model.live="direction" :label="$tr('النوع', 'Type')" size="sm">
                <option value="all">{{ $tr('الكل (إيداع وسحب)', 'All (Deposits & Withdrawals)') }}</option>
                <option value="deposit">{{ $tr('إيداعات نقدية فقط (+)', 'Deposits only (+)') }}</option>
                <option value="withdrawal">{{ $tr('سحوبات نقدية فقط (−)', 'Withdrawals only (−)') }}</option>
            </flux:select>

            <flux:select wire:model.live="source" :label="$tr('المصدر', 'Source')" size="sm">
                <option value="all">{{ $tr('كل المصادر', 'All sources') }}</option>
                <option value="treasury_deposit">{{ $tr('إيداع في الخزينة', 'Treasury deposits') }}</option>
                <option value="shift_cash_in">{{ $tr('إيداع في درج الكاشير', 'POS drawer cash-in') }}</option>
                <option value="treasury_withdrawal">{{ $tr('سحب من الخزينة', 'Treasury withdrawals') }}</option>
                <option value="shift_cash_out">{{ $tr('سحب من درج الكاشير', 'POS drawer cash-out') }}</option>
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
                    'ملاحظة مهمة: يعرض هذا التقرير السحوبات والإيداعات النقدية المباشرة فقط (من الخزائن والبنوك وأدراج الكاشير)، منفصلةً تمامًا عن المصروفات التشغيلية، التحويلات الداخلية، ترحيل الدرج، وحركات باقي المديونية للعملاء وسداد الموردين.',
                    'Note: Shows manual cash withdrawals and deposits from treasury accounts and POS drawers only — completely separate from operating expenses, internal transfers, safe deposits, POS change-as-debt movements, and customer/supplier settlements.'
                ) }}
            </div>
            @if ($hasActiveNarrowing)
                <flux:button type="button" size="xs" variant="subtle" icon="x-mark" wire:click="clearFilters">
                    {{ $tr('مسح الفلاتر', 'Clear filters') }}
                </flux:button>
            @endif
        </div>
    </flux:card>

    {{-- Breakdown Cards (By Channel & By Employee) --}}
    @if ($filteredCount > 0)
        <div class="grid gap-4 lg:grid-cols-2">
            {{-- By Channel --}}
            <flux:card class="space-y-3 p-4">
                <div class="flex items-center justify-between gap-2">
                    <h3 class="text-sm font-bold text-zinc-900 dark:text-white">{{ $tr('حسب الخزينة / الدرج', 'By Account / Drawer') }}</h3>
                    <span class="text-xs text-text-muted">{{ count($byChannel) }}</span>
                </div>
                <div class="space-y-2">
                    @foreach (array_slice($byChannel, 0, 8) as $chRow)
                        @php
                            $chLabel = $isArabic ? $chRow['label_ar'] : ($chRow['label_en'] ?: $chRow['label_ar']);
                            $chNetPos = bccomp((string) $chRow['net'], '0', 4) >= 0;
                        @endphp
                        <div class="rounded-lg border border-zinc-100 px-3 py-2 text-xs dark:border-zinc-800">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <span class="font-bold text-zinc-900 dark:text-white">{{ $chLabel }}</span>
                                <span class="text-[11px] text-text-muted">{{ $chRow['count'] }} {{ $tr('حركة', 'entries') }}</span>
                            </div>
                            <div class="mt-1.5 flex flex-wrap items-center gap-3 tabular-nums" dir="ltr">
                                <span class="text-emerald-700 dark:text-emerald-300">+{{ $money($chRow['deposits']) }}</span>
                                <span class="text-rose-700 dark:text-rose-300">−{{ $money($chRow['withdrawals']) }}</span>
                                <span class="ms-auto font-extrabold {{ $chNetPos ? 'text-emerald-700 dark:text-emerald-300' : 'text-rose-700 dark:text-rose-300' }}">
                                    {{ $signedMoney($chRow['net']) }}
                                </span>
                            </div>
                        </div>
                    @endforeach
                </div>
            </flux:card>

            {{-- By Employee --}}
            <flux:card class="space-y-3 p-4">
                <div class="flex items-center justify-between gap-2">
                    <h3 class="text-sm font-bold text-zinc-900 dark:text-white">{{ $tr('حسب الموظف', 'By Staff') }}</h3>
                    <span class="text-xs text-text-muted">{{ count($byUser) }}</span>
                </div>
                <div class="space-y-2">
                    @foreach (array_slice($byUser, 0, 8) as $uRow)
                        @php
                            $isUserSelected = (string) $userId === (string) $uRow['user_id'];
                            $uNetPos = bccomp((string) $uRow['net'], '0', 4) >= 0;
                        @endphp
                        <button
                            type="button"
                            wire:click="filterByUser('{{ $uRow['user_id'] }}')"
                            class="block w-full rounded-lg border px-3 py-2 text-start text-xs transition {{ $isUserSelected ? 'border-primary bg-primary/10 ring-1 ring-primary' : 'border-zinc-100 hover:bg-zinc-50 dark:border-zinc-800 dark:hover:bg-zinc-900/50' }}"
                        >
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <span class="font-bold text-zinc-900 dark:text-white">{{ $uRow['name'] }}</span>
                                <span class="text-[11px] text-text-muted">{{ $uRow['count'] }} {{ $tr('حركة', 'entries') }}</span>
                            </div>
                            <div class="mt-1.5 flex flex-wrap items-center gap-3 tabular-nums" dir="ltr">
                                <span class="text-emerald-700 dark:text-emerald-300">+{{ $money($uRow['deposits']) }}</span>
                                <span class="text-rose-700 dark:text-rose-300">−{{ $money($uRow['withdrawals']) }}</span>
                                <span class="ms-auto font-extrabold {{ $uNetPos ? 'text-emerald-700 dark:text-emerald-300' : 'text-rose-700 dark:text-rose-300' }}">
                                    {{ $signedMoney($uRow['net']) }}
                                </span>
                            </div>
                        </button>
                    @endforeach
                </div>
            </flux:card>
        </div>
    @endif

    {{-- Inline Selected Entry Detail Card --}}
    @if ($selectedEntry !== null)
        @php
            [$selSrcLabel, $selSrcTone] = $sourceMeta($selectedEntry['source']);
            $selChannel = $isArabic ? $selectedEntry['channel_ar'] : ($selectedEntry['channel_en'] ?: $selectedEntry['channel_ar']);
            $selIsDeposit = $selectedEntry['direction'] === 'deposit';
        @endphp
        <flux:card class="space-y-4 border-primary/40 p-4 sm:p-5">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="space-y-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="inline-flex rounded-full px-2.5 py-0.5 text-xs font-bold {{ $selSrcTone }}">{{ $selSrcLabel }}</span>
                        <h3 class="text-base font-extrabold text-zinc-900 dark:text-white">
                            {{ $selIsDeposit ? $tr('تفاصيل حركة الإيداع', 'Deposit details') : $tr('تفاصيل حركة السحب', 'Withdrawal details') }}
                        </h3>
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
                <div class="rounded-lg border p-3 {{ $selIsDeposit ? 'border-emerald-200 bg-emerald-50/50 dark:border-emerald-900/50 dark:bg-emerald-950/20' : 'border-rose-200 bg-rose-50/50 dark:border-rose-900/50 dark:bg-rose-950/20' }}">
                    <div class="text-xs text-text-muted">{{ $tr('المبلغ', 'Amount') }}</div>
                    <div class="mt-1 text-xl font-extrabold tabular-nums {{ $selIsDeposit ? 'text-emerald-700 dark:text-emerald-300' : 'text-rose-700 dark:text-rose-300' }}" dir="ltr">
                        {{ $selIsDeposit ? '+' : '−' }}{{ $money($selectedEntry['amount']) }} {{ $tr('ج.م', 'EGP') }}
                    </div>
                </div>
                <div class="rounded-lg border border-zinc-200 p-3 dark:border-zinc-800">
                    <div class="text-xs text-text-muted">{{ $tr('الخزينة / الدرج', 'Account / Drawer') }}</div>
                    <div class="mt-1 text-sm font-bold">{{ $selChannel }}</div>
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
                {{ $viewMode === 'daily' ? $tr('ملخص السحب والإيداع يوم بيوم', 'Day-by-Day Cash Flow Summary') : $tr('سجل السحب والإيداع النقدي بالتفصيل', 'Detailed Cash Withdrawals & Deposits Ledger') }}
                <span class="ms-1.5 text-xs font-normal text-text-muted">
                    ({{ $filteredCount }} {{ $tr('حركة', 'entries') }} ·
                    <span class="font-bold tabular-nums text-emerald-700 dark:text-emerald-300" dir="ltr">+{{ $money($filteredDeposits) }}</span> /
                    <span class="font-bold tabular-nums text-rose-700 dark:text-rose-300" dir="ltr">−{{ $money($filteredWithdrawals) }}</span>)
                </span>
            </div>
            <div class="text-xs text-text-muted">
                {{ $tr('مرتب من الأحدث إلى الأقدم', 'Newest first') }}
            </div>
        </div>

        @if ($filteredCount === 0)
            <div class="p-8 text-center">
                <div class="text-sm font-bold text-zinc-800 dark:text-zinc-200">
                    {{ $tr('لا توجد أي حركات سحب أو إيداع نقدي في هذه المدة أو حسب الفلاتر المختارة.', 'No cash withdrawals or deposits found in this period or matching filters.') }}
                </div>
                <p class="mt-1 text-xs text-text-muted">
                    {{ $tr('جرّب توسيع المدة إلى "كل الفترات" أو مسح الفلاتر.', 'Try expanding the period to "All time" or clearing filters.') }}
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
                </div>
            </div>
        @elseif ($viewMode === 'daily')
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-zinc-200 text-sm dark:divide-zinc-800">
                    <thead class="bg-zinc-50 text-xs font-semibold text-text-muted dark:bg-zinc-900/70">
                        <tr>
                            <th class="px-3 py-3 text-start">{{ $tr('التاريخ', 'Date') }}</th>
                            <th class="px-3 py-3 text-center">{{ $tr('العدد', 'Count') }}</th>
                            <th class="px-3 py-3 text-end">{{ $tr('إيداع خزينة', 'Treasury deposit') }}</th>
                            <th class="px-3 py-3 text-end">{{ $tr('إيداع درج', 'POS cash in') }}</th>
                            <th class="px-3 py-3 text-end">{{ $tr('سحب خزينة', 'Treasury withdrawal') }}</th>
                            <th class="px-3 py-3 text-end">{{ $tr('سحب درج', 'POS cash out') }}</th>
                            <th class="px-3 py-3 text-end">{{ $tr('صافي اليوم', 'Day Net') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800/80">
                        @foreach ($byDay as $dayRow)
                            @php($dayNetPos = bccomp((string) $dayRow['net'], '0', 4) >= 0)
                            <tr class="hover:bg-zinc-50/70 dark:hover:bg-zinc-900/40">
                                <td class="whitespace-nowrap px-3 py-3 font-bold tabular-nums" dir="ltr">{{ $dayRow['date'] }}</td>
                                <td class="whitespace-nowrap px-3 py-3 text-center text-xs font-semibold tabular-nums">{{ $dayRow['count'] }}</td>
                                <td class="whitespace-nowrap px-3 py-3 text-end text-xs tabular-nums text-emerald-700 dark:text-emerald-300" dir="ltr">{{ bccomp($dayRow['treasury_deposit'], '0', 4) > 0 ? '+'.$money($dayRow['treasury_deposit']) : '—' }}</td>
                                <td class="whitespace-nowrap px-3 py-3 text-end text-xs tabular-nums text-teal-700 dark:text-teal-300" dir="ltr">{{ bccomp($dayRow['shift_cash_in'], '0', 4) > 0 ? '+'.$money($dayRow['shift_cash_in']) : '—' }}</td>
                                <td class="whitespace-nowrap px-3 py-3 text-end text-xs tabular-nums text-rose-700 dark:text-rose-300" dir="ltr">{{ bccomp($dayRow['treasury_withdrawal'], '0', 4) > 0 ? '−'.$money($dayRow['treasury_withdrawal']) : '—' }}</td>
                                <td class="whitespace-nowrap px-3 py-3 text-end text-xs tabular-nums text-purple-700 dark:text-purple-300" dir="ltr">{{ bccomp($dayRow['shift_cash_out'], '0', 4) > 0 ? '−'.$money($dayRow['shift_cash_out']) : '—' }}</td>
                                <td class="whitespace-nowrap px-3 py-3 text-end font-extrabold tabular-nums {{ $dayNetPos ? 'text-emerald-700 dark:text-emerald-300' : 'text-rose-700 dark:text-rose-300' }}" dir="ltr">{{ $signedMoney($dayRow['net']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot class="border-t-2 border-zinc-200 bg-zinc-50/90 font-bold dark:border-zinc-700 dark:bg-zinc-900/70">
                        <tr>
                            <td class="px-3 py-3 text-xs">{{ $tr('إجمالي الأيام:', 'Grand Total:') }}</td>
                            <td class="px-3 py-3 text-center text-xs tabular-nums">{{ $filteredCount }}</td>
                            <td class="px-3 py-3 text-end text-xs tabular-nums text-emerald-700 dark:text-emerald-300" colspan="2" dir="ltr">
                                {{ $tr('إيداعات:', 'In:') }} +{{ $money($filteredDeposits) }}
                            </td>
                            <td class="px-3 py-3 text-end text-xs tabular-nums text-rose-700 dark:text-rose-300" colspan="2" dir="ltr">
                                {{ $tr('سحوبات:', 'Out:') }} −{{ $money($filteredWithdrawals) }}
                            </td>
                            <td class="whitespace-nowrap px-3 py-3 text-end text-base font-extrabold tabular-nums {{ $filteredNetPositive ? 'text-emerald-700 dark:text-emerald-300' : 'text-rose-700 dark:text-rose-300' }}" dir="ltr">
                                {{ $signedMoney($filteredNet) }}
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
                            <th class="px-3 py-3 text-start">{{ $tr('النوع / المصدر', 'Type / Source') }}</th>
                            <th class="px-3 py-3 text-start">{{ $tr('البيان / السبب', 'Description') }}</th>
                            <th class="px-3 py-3 text-start">{{ $tr('الخزينة / الدرج', 'Account / Drawer') }}</th>
                            <th class="px-3 py-3 text-start">{{ $tr('الموظف', 'Recorded by') }}</th>
                            <th class="px-3 py-3 text-end">{{ $tr('المبلغ', 'Amount') }}</th>
                            <th class="print:hidden px-3 py-3 text-end">{{ $tr('تفاصيل', 'Details') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800/80">
                        @foreach ($entries as $idx => $entry)
                            @php
                                [$srcLabel, $srcTone] = $sourceMeta($entry['source']);
                                $channelText = $isArabic ? $entry['channel_ar'] : ($entry['channel_en'] ?: $entry['channel_ar']);
                                $rowNum = (($entries->currentPage() - 1) * $entries->perPage()) + $idx + 1;
                                $isSelected = $selectedEntryKey === $entry['entry_key'];
                                $isDeposit = $entry['direction'] === 'deposit';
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
                                <td class="whitespace-nowrap px-3 py-3 text-end text-sm font-extrabold tabular-nums {{ $isDeposit ? 'text-emerald-700 dark:text-emerald-300' : 'text-rose-700 dark:text-rose-300' }}" dir="ltr">
                                    {{ $isDeposit ? '+' : '−' }}{{ $money($entry['amount']) }}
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
                            <td class="px-3 py-3 text-xs" colspan="6">
                                {{ $tr('ملخص الحركات الظاهرة:', 'Filtered Summary:') }}
                                <span class="ms-2 tabular-nums text-emerald-700 dark:text-emerald-300" dir="ltr">{{ $tr('الإيداعات:', 'Deposits:') }} +{{ $money($filteredDeposits) }}</span>
                                <span class="mx-1.5 text-text-muted">|</span>
                                <span class="tabular-nums text-rose-700 dark:text-rose-300" dir="ltr">{{ $tr('السحوبات:', 'Withdrawals:') }} −{{ $money($filteredWithdrawals) }}</span>
                            </td>
                            <td class="whitespace-nowrap px-3 py-3 text-end text-base font-extrabold tabular-nums {{ $filteredNetPositive ? 'text-emerald-700 dark:text-emerald-300' : 'text-rose-700 dark:text-rose-300' }}" dir="ltr">
                                {{ $signedMoney($filteredNet) }}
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
</x-app.page>
