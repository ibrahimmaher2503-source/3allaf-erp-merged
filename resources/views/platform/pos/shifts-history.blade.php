<?php

declare(strict_types=1);

use App\Modules\Retail\Enums\ShiftState;
use App\Modules\Retail\Models\CashMovement;
use App\Modules\Retail\Models\PosShift;
use App\Modules\Retail\Models\ShiftClosingSubmission;
use App\Modules\Retail\Services\ShiftExpectedTotalsService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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

    #[Url(as: 'status', except: 'all')]
    public string $status = 'all';

    #[Url(as: 'cashier', except: '')]
    public string $cashierId = '';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'shift', except: null)]
    public ?int $selectedShiftId = null;

    public function mount(): void
    {
        if ($this->period !== 'custom' && $this->fromDate === '' && $this->toDate === '') {
            [$this->fromDate, $this->toDate] = $this->presetDates($this->period);
        }

        if ($this->selectedShiftId === null) {
            $openShiftId = $this->visibleShifts()->open()->latest('opened_at')->value('id');
            if ($openShiftId !== null) {
                $this->selectedShiftId = (int) $openShiftId;
            }
        }
    }

    public function updatedPeriod(string $value): void
    {
        if ($value !== 'custom') {
            [$this->fromDate, $this->toDate] = $this->presetDates($value);
        }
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

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    public function updatedCashierId(): void
    {
        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function applyPeriod(string $preset): void
    {
        $this->period = $preset;
        [$this->fromDate, $this->toDate] = $this->presetDates($preset);
        $this->resetPage();
    }

    public function selectShift(int $id): void
    {
        $shift = $this->visibleShifts()->find($id);
        if ($shift === null) {
            $this->selectedShiftId = null;

            return;
        }
        $this->selectedShiftId = $this->selectedShiftId === $shift->id ? null : $shift->id;
    }

    public function closeShiftDetail(): void
    {
        $this->selectedShiftId = null;
    }

    /** @return numeric-string */
    private function decimal(mixed $value, int $scale = 2): string
    {
        $raw = trim((string) ($value ?? ''));
        if ($raw === '' || ! is_numeric($raw)) {
            return bcadd('0', '0', $scale);
        }

        return bcadd($raw, '0', $scale);
    }

    private function parseDateBoundary(string $value, bool $endOfDay): ?Carbon
    {
        $trimmed = trim($value);
        if ($trimmed === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) !== 1) {
            return null;
        }

        try {
            $date = Carbon::createFromFormat('!Y-m-d', $trimmed);
        } catch (Throwable) {
            return null;
        }

        return $date instanceof Carbon ? ($endOfDay ? $date->endOfDay() : $date->startOfDay()) : null;
    }

    /** @return array{0: string, 1: string} */
    private function presetDates(string $preset): array
    {
        return match ($preset) {
            'today' => [now()->toDateString(), now()->toDateString()],
            '7d' => [now()->subDays(6)->toDateString(), now()->toDateString()],
            'this_month' => [now()->startOfMonth()->toDateString(), now()->toDateString()],
            'last_month' => [now()->subMonthNoOverflow()->startOfMonth()->toDateString(), now()->subMonthNoOverflow()->endOfMonth()->toDateString()],
            '30d' => [now()->subDays(29)->toDateString(), now()->toDateString()],
            'all' => ['', ''],
            default => [$this->fromDate, $this->toDate],
        };
    }

    /** @return Builder<PosShift> */
    private function visibleShifts(): Builder
    {
        return PosShift::query()->visibleTo(Auth::user());
    }

    /** @return Builder<PosShift> */
    private function filteredQuery(): Builder
    {
        $from = $this->parseDateBoundary($this->fromDate, false);
        $to = $this->parseDateBoundary($this->toDate, true);
        $search = trim($this->search);

        return $this->visibleShifts()
            ->when($from !== null, fn (Builder $query) => $query->where('opened_at', '>=', $from))
            ->when($to !== null, fn (Builder $query) => $query->where('opened_at', '<=', $to))
            ->when($this->status !== 'all', fn (Builder $query) => $query->where('status', $this->status))
            ->when($this->cashierId !== '', fn (Builder $query) => $query->where('cashier_id', (int) $this->cashierId))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $numeric = ltrim($search, '#');
                $query->where(function (Builder $inner) use ($search, $numeric): void {
                    if (ctype_digit($numeric) && $numeric !== '') {
                        $inner->orWhere('pos_shifts.id', (int) $numeric);
                    }
                    $inner->orWhere('policy_notes', 'like', "%{$search}%")
                        ->orWhere('variance_approval_note', 'like', "%{$search}%")
                        ->orWhereHas('cashier', fn (Builder $cashier) => $cashier->where('name', 'like', "%{$search}%"))
                        ->orWhereHas('cashDrawer', fn (Builder $drawer) => $drawer
                            ->where('name_ar', 'like', "%{$search}%")
                            ->orWhere('name_en', 'like', "%{$search}%")
                            ->orWhere('code', 'like', "%{$search}%"));
                });
            });
    }

    /** @return array<string, mixed> */
    public function with(): array
    {
        $user = Auth::user();
        $canSeeExpected = $user->can('shifts_cash_movements.approve');
        $filtered = $this->filteredQuery();

        $shifts = (clone $filtered)
            ->with(['branch', 'store', 'cashDrawer', 'cashier', 'closingSubmissions'])
            ->orderByDesc('opened_at')
            ->orderByDesc('id')
            ->paginate(20);

        $pageShiftIds = $shifts->getCollection()->modelKeys();
        $salesByShift = $pageShiftIds === []
            ? collect()
            : DB::table('sales')
                ->whereIn('shift_id', $pageShiftIds)
                ->whereIn('status', ['approved', 'gift_card_sold'])
                ->groupBy('shift_id')
                ->selectRaw('shift_id, COUNT(*) as sales_count, COALESCE(SUM(payable_total), 0) as sales_total')
                ->get()
                ->keyBy('shift_id');

        $movementsByShift = $pageShiftIds === []
            ? collect()
            : DB::table('cash_movements')
                ->whereIn('shift_id', $pageShiftIds)
                ->groupBy('shift_id')
                ->selectRaw('shift_id, COALESCE(SUM(CASE WHEN amount >= 0 THEN amount ELSE 0 END), 0) as cash_in, COALESCE(SUM(CASE WHEN amount < 0 THEN -amount ELSE 0 END), 0) as cash_out')
                ->get()
                ->keyBy('shift_id');

        $periodRow = (clone $filtered)
            ->selectRaw(
                'COUNT(*) as total_shifts, '
                ."COALESCE(SUM(CASE WHEN status = 'open' THEN 1 ELSE 0 END), 0) as open_shifts, "
                ."COALESCE(SUM(CASE WHEN status IN ('closed', 'closing_submitted', 'variance_review') THEN 1 ELSE 0 END), 0) as closed_shifts, "
                .'COALESCE(SUM(opening_cash), 0) as opening_total, '
                .'COALESCE(SUM(closing_cash), 0) as closing_total'
            )
            ->first();

        $matchingShiftIds = (clone $filtered)->select('pos_shifts.id');
        $periodSalesRow = DB::table('sales')
            ->whereIn('shift_id', $matchingShiftIds)
            ->whereIn('status', ['approved', 'gift_card_sold'])
            ->selectRaw('COUNT(*) as sales_count, COALESCE(SUM(payable_total), 0) as sales_total')
            ->first();

        $netVariance = null;
        if ($canSeeExpected) {
            $latestAttempts = DB::table('shift_closing_submissions')
                ->whereIn('shift_id', (clone $filtered)->select('pos_shifts.id'))
                ->groupBy('shift_id')
                ->selectRaw('shift_id, MAX(attempt) as max_attempt');

            $varianceRow = DB::table('shift_closing_submissions as s')
                ->joinSub($latestAttempts, 'latest', fn ($join) => $join->on('latest.shift_id', '=', 's.shift_id')->on('latest.max_attempt', '=', 's.attempt'))
                ->selectRaw('COALESCE(SUM(s.cash_variance), 0) as net_cash_variance')
                ->first();

            $netVariance = $this->decimal($varianceRow->net_cash_variance ?? '0', 2);
        }

        $cashierOptions = DB::table('pos_shifts')
            ->join('users', 'users.id', '=', 'pos_shifts.cashier_id')
            ->whereIn('pos_shifts.id', $this->visibleShifts()->select('pos_shifts.id'))
            ->groupBy('users.id', 'users.name')
            ->orderBy('users.name')
            ->select('users.id', 'users.name')
            ->get();

        $isArabic = str_starts_with(app()->getLocale(), 'ar');
        $selectedDetail = null;
        if ($this->selectedShiftId !== null) {
            $selected = $this->visibleShifts()
                ->with(['branch', 'store', 'cashDrawer', 'cashier', 'varianceApprover', 'closingSubmissions.submitter', 'cashMovements.creator'])
                ->find($this->selectedShiftId);

            if ($selected !== null) {
                $submission = $selected->closingSubmissions->sortByDesc('attempt')->first();
                $expectedTotals = null;
                $expectedError = null;
                if ($canSeeExpected) {
                    try {
                        $expectedTotals = app(ShiftExpectedTotalsService::class)->derive($selected);
                    } catch (Throwable $exception) {
                        Log::warning('Shift breakdown expected totals derivation failed.', [
                            'shift_id' => $selected->id,
                            'error' => $exception->getMessage(),
                        ]);
                        $expectedError = $exception instanceof InvalidArgumentException
                            ? $exception->getMessage()
                            : ($isArabic
                                ? 'تعذر حساب الإجمالي المتوقع تلقائياً لهذه الوردية بسبب تضارب في بيانات الوردية.'
                                : __('Unable to derive expected totals automatically for this shift.'));
                    }
                }
                $salesSummary = DB::table('sales')
                    ->where('shift_id', $selected->id)
                    ->whereIn('status', ['approved', 'gift_card_sold'])
                    ->selectRaw('COUNT(*) as sales_count, COALESCE(SUM(payable_total), 0) as sales_total')
                    ->first();

                $selectedDetail = [
                    'shift' => $selected,
                    'submission' => $submission,
                    'expected' => $expectedTotals,
                    'expected_error' => $expectedError,
                    'sales_count' => (int) ($salesSummary->sales_count ?? 0),
                    'sales_total' => $this->decimal($salesSummary->sales_total ?? '0', 2),
                ];
            }
        }

        return [
            'shifts' => $shifts,
            'salesByShift' => $salesByShift,
            'movementsByShift' => $movementsByShift,
            'periodStats' => [
                'total_shifts' => (int) ($periodRow->total_shifts ?? 0),
                'open_shifts' => (int) ($periodRow->open_shifts ?? 0),
                'closed_shifts' => (int) ($periodRow->closed_shifts ?? 0),
                'opening_total' => $this->decimal($periodRow->opening_total ?? '0', 2),
                'closing_total' => $this->decimal($periodRow->closing_total ?? '0', 2),
                'sales_count' => (int) ($periodSalesRow->sales_count ?? 0),
                'sales_total' => $this->decimal($periodSalesRow->sales_total ?? '0', 2),
                'net_variance' => $netVariance,
            ],
            'cashierOptions' => $cashierOptions,
            'selectedDetail' => $selectedDetail,
            'canSeeExpected' => $canSeeExpected,
            'isArabic' => $isArabic,
        ];
    }
}; ?>

@php
    $tr = fn (string $ar, string $en): string => $isArabic ? $ar : $en;
    $money = fn ($value): string => number_format((float) $value, 2);
    $safeDec = fn (mixed $value): string => is_numeric(trim((string) ($value ?? ''))) ? trim((string) $value) : '0';

    $statusBadge = fn (ShiftState $state): array => match ($state) {
        ShiftState::Open => [$tr('مفتوحة الآن', 'Open'), 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300'],
        ShiftState::ClosingSubmitted => [$tr('بانتظار مراجعة الإغلاق', 'Closing submitted'), 'bg-amber-100 text-amber-800 dark:bg-amber-950/60 dark:text-amber-300'],
        ShiftState::VarianceReview => [$tr('مراجعة فرق الحساب', 'Variance review'), 'bg-orange-100 text-orange-800 dark:bg-orange-950/60 dark:text-orange-300'],
        ShiftState::Closed => [$tr('مغلقة ومعتمدة', 'Closed'), 'bg-zinc-200 text-zinc-800 dark:bg-zinc-700 dark:text-zinc-200'],
        ShiftState::Cancelled => [$tr('ملغاة', 'Cancelled'), 'bg-rose-100 text-rose-800 dark:bg-rose-950/60 dark:text-rose-300'],
    };

    $movementTypeLabel = fn (string $type): string => CashMovement::localizedTypeLabel($type, $isArabic);

    $varianceInfo = function (?string $variance) use ($tr, $money): array {
        if ($variance === null || ! is_numeric(trim($variance))) {
            return ['—', 'bg-zinc-100 text-zinc-600 dark:bg-zinc-800 dark:text-zinc-300'];
        }
        $normalizedVariance = trim($variance);
        $cmp = bccomp($normalizedVariance, '0', 2);
        if ($cmp === 0) {
            return [$tr('مطابق 0.00', 'Exact 0.00'), 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300'];
        }
        if ($cmp < 0) {
            return [$tr('عجز ', 'Shortage ').$money($normalizedVariance), 'bg-rose-100 text-rose-800 dark:bg-rose-950/60 dark:text-rose-300'];
        }

        return [$tr('زيادة +', 'Overage +').$money($normalizedVariance), 'bg-sky-100 text-sky-800 dark:bg-sky-950/60 dark:text-sky-300'];
    };
@endphp

<x-app.page
    :title="$tr('سجل كل الورديات', 'All shifts history')"
    :description="$tr('مراجعة أي وردية في أي تاريخ (بدأت بكام، باعت بكام، وانتهت بكام) مع شرح مبسط للحسابات.', 'Inspect any POS shift across any date range: opening cash, sales, closing cash, and simplified reconciliation.')"
    max-width="7xl"
    class="space-y-6"
>
    <x-slot:actions>
        <x-tables.resource-toolbar>
            <flux:button href="{{ route('pos.shift') }}" variant="subtle" icon="banknotes" wire:navigate>{{ $tr('الوردية الحالية والتحصيل', 'Current shift') }}</flux:button>
            <flux:button href="{{ route('treasury.accounts') }}" variant="subtle" icon="building-library" wire:navigate>{{ $tr('الخزينة والبنوك', 'Treasury & banks') }}</flux:button>
            @can('pos_sales.create')
                <flux:button href="{{ route('pos') }}" variant="primary" icon="shopping-cart" wire:navigate>{{ __('Open POS') }}</flux:button>
            @endcan
        </x-tables.resource-toolbar>
    </x-slot:actions>

    {{-- Period summary KPIs --}}
    <div class="grid gap-3 sm:grid-cols-2 {{ $canSeeExpected ? 'lg:grid-cols-4' : 'lg:grid-cols-3' }}">
        <flux:card class="p-4">
            <div class="text-xs font-medium text-text-muted">{{ $tr('إجمالي الورديات في الفترة', 'Shifts in period') }}</div>
            <div class="mt-1 text-2xl font-extrabold tabular-nums">{{ $periodStats['total_shifts'] }}</div>
            <div class="mt-1 flex flex-wrap gap-2 text-xs text-text-muted">
                <span>{{ $tr('مغلقة', 'Closed') }}: <strong class="tabular-nums">{{ $periodStats['closed_shifts'] }}</strong></span>
                <span>·</span>
                <span>{{ $tr('مفتوحة', 'Open') }}: <strong class="tabular-nums text-emerald-700 dark:text-emerald-300">{{ $periodStats['open_shifts'] }}</strong></span>
            </div>
        </flux:card>

        <flux:card class="border-primary/25 bg-primary/5 p-4">
            <div class="text-xs font-medium text-text-muted">{{ $tr('إجمالي المبيعات المعتمدة', 'Approved sales total') }}</div>
            <div class="mt-1 text-2xl font-extrabold tabular-nums text-primary" dir="ltr">{{ $money($periodStats['sales_total']) }}</div>
            <div class="mt-1 text-xs text-text-muted">{{ $tr('عدد الفواتير', 'Invoices') }}: <strong class="tabular-nums">{{ $periodStats['sales_count'] }}</strong></div>
        </flux:card>

        <flux:card class="p-4">
            <div class="text-xs font-medium text-text-muted">{{ $tr('مجموع الكاش المسلم عند الإغلاق', 'Total closing cash counted') }}</div>
            <div class="mt-1 text-2xl font-extrabold tabular-nums" dir="ltr">{{ $money($periodStats['closing_total']) }}</div>
            <div class="mt-1 text-xs text-text-muted">{{ $tr('إجمالي عهد البداية', 'Opening floats') }}: <span class="tabular-nums" dir="ltr">{{ $money($periodStats['opening_total']) }}</span></div>
        </flux:card>

        @if ($canSeeExpected)
            @php
                [$netLabel, $netTone] = $varianceInfo($periodStats['net_variance']);
            @endphp
            <flux:card class="p-4">
                <div class="text-xs font-medium text-text-muted">{{ $tr('صافي فرق الحسابات (عجز / زيادة)', 'Net cash variance') }}</div>
                <div class="mt-2">
                    <span class="inline-flex rounded-full px-3 py-1 text-sm font-bold tabular-nums {{ $netTone }}" dir="ltr">{{ $netLabel }}</span>
                </div>
                <div class="mt-2 text-xs text-text-muted">{{ $tr('مجموع (الفعلي − المتوقع) للورديات المغلقة', 'Sum of (actual − expected) for closed shifts') }}</div>
            </flux:card>
        @endif
    </div>

    {{-- Filters & 1-click period presets --}}
    <flux:card class="space-y-4 p-4 sm:p-5">
        <div class="flex flex-wrap items-center gap-2">
            <span class="text-xs font-semibold text-text-muted">{{ $tr('اختر الفترة بسرعة:', 'Quick period:') }}</span>
            @foreach ([
                ['today', $tr('اليوم', 'Today')],
                ['7d', $tr('آخر 7 أيام', 'Last 7 days')],
                ['this_month', $tr('هذا الشهر', 'This month')],
                ['last_month', $tr('الشهر الماضي', 'Last month')],
                ['30d', $tr('آخر 30 يوماً', 'Last 30 days')],
                ['all', $tr('كل الورديات', 'All time')],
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

        <div class="grid grid-cols-1 items-end gap-3 sm:grid-cols-2 lg:grid-cols-5">
            <flux:input type="date" wire:model.live="fromDate" :label="$tr('من تاريخ', 'From date')" size="sm" />
            <flux:input type="date" wire:model.live="toDate" :label="$tr('إلى تاريخ', 'To date')" size="sm" />
            <flux:select wire:model.live="cashierId" :label="$tr('الكاشير', 'Cashier')" size="sm">
                <option value="">{{ $tr('كل الكاشيرية', 'All cashiers') }}</option>
                @foreach ($cashierOptions as $cashierOption)
                    <option value="{{ $cashierOption->id }}">{{ $cashierOption->name }}</option>
                @endforeach
            </flux:select>
            <flux:select wire:model.live="status" :label="$tr('الحالة', 'Status')" size="sm">
                <option value="all">{{ $tr('كل الحالات', 'All statuses') }}</option>
                <option value="open">{{ $tr('مفتوحة الآن', 'Open') }}</option>
                <option value="closed">{{ $tr('مغلقة ومعتمدة', 'Closed') }}</option>
                <option value="closing_submitted">{{ $tr('بانتظار مراجعة الإغلاق', 'Closing submitted') }}</option>
                <option value="variance_review">{{ $tr('مراجعة فرق الحساب', 'Variance review') }}</option>
                <option value="cancelled">{{ $tr('ملغاة', 'Cancelled') }}</option>
            </flux:select>
            <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :label="$tr('بحث', 'Search')" :placeholder="$tr('رقم الوردية أو اسم الكاشير أو الدرج', 'Shift #, cashier or drawer')" size="sm" />
        </div>
    </flux:card>

    {{-- Selected Shift Breakdown Panel --}}
    @if ($selectedDetail)
        @php
            $selShift = $selectedDetail['shift'];
            $selSub = $selectedDetail['submission'];
            $selExp = $selectedDetail['expected'];
            $selExpError = $selectedDetail['expected_error'] ?? null;
            $selDrawerName = $isArabic ? ($selShift->cashDrawer?->name_ar ?: $selShift->cashDrawer?->name_en) : ($selShift->cashDrawer?->name_en ?: $selShift->cashDrawer?->name_ar);
            $selActual = $selSub?->actual_cash ?? $selShift->closing_cash;
            $selVariance = $selSub?->cash_variance ?? ($selActual !== null && $selExp !== null ? bcsub($safeDec($selActual), $safeDec($selExp['expected_cash'] ?? '0'), 2) : null);
            [$selVarLabel, $selVarTone] = $varianceInfo($selVariance !== null ? (string) $selVariance : null);
        @endphp
        <flux:card id="shift-detail-panel" class="scroll-mt-24 space-y-5 border-primary/30 p-5" x-data x-init="$el.scrollIntoView({ behavior: 'smooth', block: 'start' })">
            <div class="flex flex-wrap items-start justify-between gap-3 border-b border-border pb-4">
                <div>
                    <div class="flex flex-wrap items-center gap-2">
                        <flux:heading size="lg">{{ $tr('تفاصيل وحسابات الوردية', 'Shift breakdown') }} <span class="font-mono" dir="ltr">#{{ $selShift->id }}</span></flux:heading>
                        @php
                            [$stLabel, $stTone] = $statusBadge($selShift->status);
                        @endphp
                        <span class="rounded-full px-2.5 py-0.5 text-xs font-semibold {{ $stTone }}">{{ $stLabel }}</span>
                    </div>
                    <flux:text class="mt-1">
                        {{ $tr('الكاشير', 'Cashier') }}: <strong>{{ $selShift->cashier?->name ?? '—' }}</strong>
                        · {{ $tr('الدرج', 'Drawer') }}: <strong>{{ $selDrawerName ?: '—' }}</strong>
                        · {{ $tr('فتحت', 'Opened') }}: <span class="font-mono" dir="ltr">{{ $selShift->opened_at?->format('Y-m-d H:i') }}</span>
                        @if ($selShift->closed_at)
                            · {{ $tr('أغلقت', 'Closed') }}: <span class="font-mono" dir="ltr">{{ $selShift->closed_at->format('Y-m-d H:i') }}</span>
                        @endif
                    </flux:text>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    @can('pos_sales.view')
                        <flux:button size="sm" variant="subtle" icon="receipt-percent" href="{{ route('pos.shift.receipts', $selShift->id) }}" wire:navigate>{{ $tr('فواتير الوردية', 'Shift receipts') }} ({{ $selectedDetail['sales_count'] }})</flux:button>
                    @endcan
                    @if ($selShift->status !== ShiftState::Open && $selShift->status !== ShiftState::Cancelled && $selSub !== null)
                        @can('shifts_cash_movements.print')
                            <flux:button size="sm" variant="subtle" icon="printer" href="{{ route('pos.shift.print.thermal', $selShift->id) }}" target="_blank">{{ $tr('طباعة حراري', 'Thermal') }}</flux:button>
                            <flux:button size="sm" variant="subtle" icon="document-arrow-down" href="{{ route('pos.shift.print.a4', $selShift->id) }}" target="_blank">A4</flux:button>
                        @endcan
                    @endif
                    <flux:button size="sm" variant="ghost" icon="x-mark" wire:click="closeShiftDetail" :aria-label="__('Close')" />
                </div>
            </div>

            {{-- Simple Step-by-Step Formula Cards --}}
            @if ($canSeeExpected && $selExp !== null)
                <div>
                    <div class="mb-2 text-xs font-semibold text-text-muted">{{ $tr('ملخص حساب درج الكاش خطوة بخطوة:', 'Step-by-step cash drawer calculation:') }}</div>
                    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-6">
                        <div class="rounded-xl border border-border bg-surface-muted/30 p-3">
                            <div class="text-xs text-text-muted">{{ $tr('1) بدأت بكام (عهدة البداية)', '1) Opening cash') }}</div>
                            <div class="mt-1 text-lg font-bold tabular-nums" dir="ltr">{{ $money($selExp['opening_float']) }}</div>
                        </div>
                        <div class="rounded-xl border border-emerald-200/70 bg-emerald-50/50 p-3 dark:border-emerald-900/50 dark:bg-emerald-950/20">
                            <div class="text-xs text-emerald-800 dark:text-emerald-300">{{ $tr('2) + صافي مبيعات الكاش', '2) + Net cash sales') }}</div>
                            <div class="mt-1 text-lg font-bold tabular-nums text-emerald-700 dark:text-emerald-300" dir="ltr">+{{ $money($selExp['cash_sales']) }}</div>
                            @if (bccomp($safeDec($selExp['cash_refunds'] ?? '0'), '0', 2) > 0)
                                <div class="text-[11px] text-rose-700 dark:text-rose-300">{{ $tr('بعد خصم مرتجعات', 'After refunds') }}: -{{ $money($selExp['cash_refunds']) }}</div>
                            @endif
                        </div>
                        <div class="rounded-xl border border-border bg-surface-muted/30 p-3">
                            <div class="text-xs text-text-muted">{{ $tr('3) +/− حركات الدرج', '3) +/- Drawer movements') }}</div>
                            <div class="mt-1 text-lg font-bold tabular-nums" dir="ltr">{{ bccomp($safeDec($selExp['cash_movements'] ?? '0'), '0', 2) >= 0 ? '+'.$money($selExp['cash_movements']) : $money($selExp['cash_movements']) }}</div>
                            <div class="text-[11px] text-text-muted">+{{ $money($selExp['cash_in']) }} / -{{ $money($selExp['cash_out']) }}</div>
                        </div>
                        <div class="rounded-xl border border-primary/30 bg-primary/5 p-3">
                            <div class="text-xs font-medium text-primary">{{ $tr('4) = المفروض في الدرج', '4) = Expected cash') }}</div>
                            <div class="mt-1 text-lg font-extrabold tabular-nums text-primary" dir="ltr">{{ $money($selSub?->expected_cash ?? $selExp['expected_cash']) }}</div>
                        </div>
                        <div class="rounded-xl border border-border bg-surface-muted/30 p-3">
                            <div class="text-xs text-text-muted">{{ $tr('5) انتهت بكام (الفعلي المعدود)', '5) Closing cash (actual)') }}</div>
                            <div class="mt-1 text-lg font-extrabold tabular-nums" dir="ltr">{{ $selActual !== null ? $money($selActual) : $tr('لم تُغلق', 'Open') }}</div>
                        </div>
                        <div class="rounded-xl border border-border bg-surface-muted/30 p-3">
                            <div class="text-xs text-text-muted">{{ $tr('6) الفرق (الفعلي − المتوقع)', '6) Variance (actual − expected)') }}</div>
                            <div class="mt-2">
                                <span class="inline-flex rounded-full px-2.5 py-0.5 text-xs font-bold tabular-nums {{ $selVarTone }}" dir="ltr">{{ $selVarLabel }}</span>
                            </div>
                        </div>
                    </div>
                </div>

                @if (bccomp($safeDec($selExp['card_sales'] ?? '0'), '0', 2) > 0 || count($selExp['expected_by_method'] ?? []) > 0)
                    <div class="rounded-lg border border-border bg-surface-muted/20 p-3 text-xs">
                        <span class="font-semibold">{{ $tr('طرق الدفع غير النقدية (فيزا / تحويل / غيره):', 'Non-cash collections:') }}</span>
                        <span class="mx-2 font-mono font-bold tabular-nums" dir="ltr">{{ $money($selExp['card_sales']) }}</span>
                        @foreach (($selExp['expected_by_method'] ?? []) as $methodCode => $methodAmount)
                            <span class="ms-2 inline-flex rounded bg-zinc-100 px-2 py-0.5 font-mono dark:bg-zinc-800" dir="ltr">{{ $methodCode }}: {{ $money($methodAmount) }}</span>
                        @endforeach
                    </div>
                @endif
            @else
                @if ($canSeeExpected && filled($selExpError))
                    <flux:callout variant="warning" icon="exclamation-triangle" :heading="$tr('تعذر احتساب المتوقع التلقائي للوردية', 'Could not derive expected shift totals')">
                        {{ $selExpError }}
                    </flux:callout>
                @endif
                <div class="grid gap-3 sm:grid-cols-3">
                    <div class="rounded-xl border border-border bg-surface-muted/30 p-3">
                        <div class="text-xs text-text-muted">{{ $tr('بدأت بكام (عهدة البداية)', 'Opening cash') }}</div>
                        <div class="mt-1 text-lg font-bold tabular-nums" dir="ltr">{{ $money($selShift->opening_cash) }}</div>
                    </div>
                    <div class="rounded-xl border border-border bg-surface-muted/30 p-3">
                        <div class="text-xs text-text-muted">{{ $tr('إجمالي المبيعات', 'Sales total') }}</div>
                        <div class="mt-1 text-lg font-bold tabular-nums" dir="ltr">{{ $money($selectedDetail['sales_total']) }}</div>
                    </div>
                    <div class="rounded-xl border border-border bg-surface-muted/30 p-3">
                        <div class="text-xs text-text-muted">{{ $tr('انتهت بكام (المسلم عند الإغلاق)', 'Closing cash') }}</div>
                        <div class="mt-1 text-lg font-bold tabular-nums" dir="ltr">{{ $selActual !== null ? $money($selActual) : $tr('مفتوحة الآن', 'Open') }}</div>
                    </div>
                </div>
            @endif

            {{-- Cash movements inside this shift --}}
            @php
                $selMovements = $selShift->cashMovements->sortByDesc('id');
                $sumMovementTypes = function (array $types) use ($selMovements, $safeDec): string {
                    $total = '0.00';
                    foreach ($selMovements as $mv) {
                        if (in_array((string) $mv->movement_type, $types, true)) {
                            $total = bcadd($total, $safeDec($mv->amount), 2);
                        }
                    }

                    return $total;
                };
                $mvCustomerReceipts = $sumMovementTypes([CashMovement::TYPE_CUSTOMER_RECEIPT]);
                $mvSupplierPayments = $sumMovementTypes([CashMovement::TYPE_SUPPLIER_PAYMENT]);
                $mvExpenses = $sumMovementTypes([CashMovement::TYPE_EXPENSE, CashMovement::TYPE_PETTY_DISBURSEMENT]);
                $mvOther = $sumMovementTypes([CashMovement::TYPE_CASH_IN, CashMovement::TYPE_CASH_OUT, CashMovement::TYPE_SAFE_DEPOSIT, CashMovement::TYPE_FLOAT_ADJUSTMENT]);
            @endphp
            <div class="space-y-2.5">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="text-xs font-semibold text-text-muted">{{ $tr('حركات درج الكاشير داخل الوردية (تحصيل العملاء / سداد الموردين / المصروفات / الإيداع والسحب)', 'Cashier drawer movements (customer receipts / supplier payments / expenses / manual)') }} ({{ $selMovements->count() }})</div>
                    @if ($selMovements->isNotEmpty())
                        <div class="flex flex-wrap gap-1.5 text-[11px] font-semibold">
                            <span class="rounded-full bg-emerald-100 px-2.5 py-0.5 text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300">{{ $tr('تحصيل عملاء:', 'Receipts:') }} <span class="font-mono tabular-nums" dir="ltr">+{{ $money($mvCustomerReceipts) }}</span></span>
                            <span class="rounded-full bg-sky-100 px-2.5 py-0.5 text-sky-800 dark:bg-sky-950/60 dark:text-sky-300">{{ $tr('سداد موردين:', 'Suppliers:') }} <span class="font-mono tabular-nums" dir="ltr">{{ $money($mvSupplierPayments) }}</span></span>
                            <span class="rounded-full bg-amber-100 px-2.5 py-0.5 text-amber-800 dark:bg-amber-950/60 dark:text-amber-300">{{ $tr('مصروفات:', 'Expenses:') }} <span class="font-mono tabular-nums" dir="ltr">{{ $money($mvExpenses) }}</span></span>
                            @if (bccomp($mvOther, '0', 2) !== 0)
                                <span class="rounded-full bg-zinc-100 px-2.5 py-0.5 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300">{{ $tr('حركات أخرى:', 'Other:') }} <span class="font-mono tabular-nums" dir="ltr">{{ bccomp($mvOther, '0', 2) >= 0 ? '+'.$money($mvOther) : $money($mvOther) }}</span></span>
                            @endif
                        </div>
                    @endif
                </div>
                <div class="overflow-x-auto rounded-lg border border-border">
                    <table class="data-table w-full text-start text-xs">
                        <thead class="border-b border-border bg-zinc-50 font-semibold text-zinc-600 dark:bg-zinc-900/50 dark:text-zinc-400">
                            <tr>
                                <th class="px-3 py-2 text-start">{{ $tr('الوقت', 'Time') }}</th>
                                <th class="px-3 py-2 text-start">{{ $tr('النوع', 'Type') }}</th>
                                <th class="px-3 py-2 text-start">{{ $tr('السبب / البيان', 'Reason') }}</th>
                                <th class="px-3 py-2 text-start">{{ $tr('المسجل', 'Recorded by') }}</th>
                                <th class="px-3 py-2 text-end">{{ $tr('المبلغ', 'Amount') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-border">
                            @forelse ($selMovements as $movement)
                                @php
                                    $isNeg = bccomp($safeDec($movement->amount), '0', 2) < 0;
                                @endphp
                                <tr>
                                    <td class="px-3 py-2 whitespace-nowrap font-mono tabular-nums" dir="ltr">{{ $movement->created_at?->format('Y-m-d H:i') }}</td>
                                    <td class="px-3 py-2 whitespace-nowrap">{{ $movementTypeLabel((string) $movement->movement_type) }}</td>
                                    <td class="px-3 py-2">
                                        {{ $movement->reason ?: '—' }}
                                        @if ($movement->reference)
                                            <span class="ms-1 font-mono text-[11px] text-text-muted" dir="ltr">({{ $movement->reference }})</span>
                                        @endif
                                    </td>
                                    <td class="px-3 py-2 whitespace-nowrap">{{ $movement->creator?->name ?? '—' }}</td>
                                    <td class="px-3 py-2 text-end font-mono font-semibold tabular-nums {{ $isNeg ? 'text-rose-700 dark:text-rose-300' : 'text-emerald-700 dark:text-emerald-300' }}" dir="ltr">
                                        {{ $isNeg ? $money($movement->amount) : '+'.$money($movement->amount) }}
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="px-3 py-4 text-center text-text-muted">{{ $tr('لم تُسجل حركات درج (تحصيل / سداد / مصروف / إيداع) في هذه الوردية بعد.', 'No drawer movements (receipts / supplier payments / expenses / deposits) recorded during this shift yet.') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </flux:card>
    @endif

    {{-- Shifts table --}}
    <div class="overflow-hidden rounded-xl border border-zinc-200 bg-white shadow-xs dark:border-zinc-700 dark:bg-zinc-800" wire:loading.class="opacity-60">
        @if ($shifts->count() > 0)
            <div class="overflow-x-auto">
                <table class="data-table w-full min-w-[64rem] text-start text-sm">
                    <thead class="border-b border-zinc-200 bg-zinc-50 text-xs font-semibold text-zinc-600 dark:border-zinc-700 dark:bg-zinc-900/50 dark:text-zinc-400">
                        <tr>
                            <th class="px-4 py-3 text-start">{{ $tr('الوردية والتاريخ', 'Shift & dates') }}</th>
                            <th class="px-4 py-3 text-start">{{ $tr('الكاشير والدرج', 'Cashier & drawer') }}</th>
                            <th class="px-4 py-3 text-end">{{ $tr('بدأت بكام', 'Opened with') }}</th>
                            <th class="px-4 py-3 text-end">{{ $tr('المبيعات', 'Sales') }}</th>
                            <th class="px-4 py-3 text-end">{{ $tr('انتهت بكام', 'Closed with') }}</th>
                            @if ($canSeeExpected)
                                <th class="px-4 py-3 text-end">{{ $tr('المتوقع والفرق', 'Expected & variance') }}</th>
                            @endif
                            <th class="px-4 py-3 text-end">{{ __('Actions') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                        @foreach ($shifts as $shift)
                            @php
                                $submission = $shift->closingSubmissions->sortByDesc('attempt')->first();
                                $salesStat = $salesByShift->get($shift->id);
                                $movStat = $movementsByShift->get($shift->id);
                                $drawerName = $isArabic ? ($shift->cashDrawer?->name_ar ?: $shift->cashDrawer?->name_en) : ($shift->cashDrawer?->name_en ?: $shift->cashDrawer?->name_ar);
                                [$stateLabel, $stateTone] = $statusBadge($shift->status);
                                $actualClose = $submission?->actual_cash ?? $shift->closing_cash;
                                $isSelected = $selectedShiftId === $shift->id;
                            @endphp
                            <tr wire:key="shift-row-{{ $shift->id }}" class="{{ $isSelected ? 'bg-primary/5 dark:bg-primary/10' : 'hover:bg-zinc-50 dark:hover:bg-zinc-700/30' }}">
                                <td class="px-4 py-3">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="font-mono font-bold text-text-primary" dir="ltr">#{{ $shift->id }}</span>
                                        <span class="rounded-full px-2 py-0.5 text-[11px] font-semibold {{ $stateTone }}">{{ $stateLabel }}</span>
                                    </div>
                                    <div class="mt-1 text-xs text-text-muted">
                                        {{ $tr('فتح', 'Open') }}: <span class="font-mono" dir="ltr">{{ $shift->opened_at?->format('Y-m-d H:i') }}</span>
                                    </div>
                                    @if ($shift->closed_at)
                                        <div class="text-xs text-text-muted">
                                            {{ $tr('إغلاق', 'Close') }}: <span class="font-mono" dir="ltr">{{ $shift->closed_at->format('Y-m-d H:i') }}</span>
                                        </div>
                                    @endif
                                </td>
                                <td class="px-4 py-3">
                                    <div class="font-medium text-text-primary">{{ $shift->cashier?->name ?? '—' }}</div>
                                    <div class="text-xs text-text-muted">{{ $drawerName ?: '—' }}</div>
                                    @if ($movStat && ((float) $movStat->cash_in > 0 || (float) $movStat->cash_out > 0))
                                        <div class="mt-0.5 font-mono text-[11px] text-text-muted" dir="ltr">
                                            {{ $tr('درج:', 'Drawer:') }} +{{ $money($movStat->cash_in) }} / -{{ $money($movStat->cash_out) }}
                                        </div>
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-end font-mono font-semibold tabular-nums" dir="ltr">
                                    {{ $money($shift->opening_cash) }}
                                    <span class="text-xs font-normal text-text-muted">{{ $shift->currency_code }}</span>
                                </td>
                                <td class="px-4 py-3 text-end">
                                    <div class="font-mono font-semibold tabular-nums" dir="ltr">{{ $money($salesStat->sales_total ?? 0) }}</div>
                                    <div class="text-xs text-text-muted">{{ (int) ($salesStat->sales_count ?? 0) }} {{ $tr('فاتورة', 'sales') }}</div>
                                </td>
                                <td class="px-4 py-3 text-end font-mono font-bold tabular-nums" dir="ltr">
                                    @if ($actualClose !== null)
                                        {{ $money($actualClose) }}
                                    @else
                                        <span class="text-xs font-normal text-text-muted">{{ $tr('لم تُغلق بعد', 'Still open') }}</span>
                                    @endif
                                </td>
                                @if ($canSeeExpected)
                                    <td class="px-4 py-3 text-end">
                                        @if ($submission !== null)
                                            @php
                                                [$vLabel, $vTone] = $varianceInfo($submission->cash_variance !== null ? (string) $submission->cash_variance : null);
                                            @endphp
                                            <div class="font-mono text-xs text-text-muted" dir="ltr">{{ $tr('متوقع:', 'Exp:') }} {{ $money($submission->expected_cash) }}</div>
                                            <div class="mt-1">
                                                <span class="inline-flex rounded-full px-2.5 py-0.5 text-[11px] font-bold tabular-nums {{ $vTone }}" dir="ltr">{{ $vLabel }}</span>
                                            </div>
                                        @else
                                            <span class="text-xs text-text-muted">{{ $tr('اضغط تفاصيل الحساب', 'Click breakdown') }}</span>
                                        @endif
                                    </td>
                                @endif
                                <td class="px-4 py-3">
                                    <div class="flex flex-wrap justify-end gap-1.5">
                                        <flux:button size="sm" :variant="$isSelected ? 'primary' : 'subtle'" icon="calculator" wire:click="selectShift({{ $shift->id }})">
                                            {{ $isSelected ? $tr('إخفاء الحساب', 'Hide details') : $tr('تفاصيل الحساب', 'Breakdown') }}
                                        </flux:button>
                                        @can('pos_sales.view')
                                            <flux:button size="sm" variant="ghost" icon="receipt-percent" href="{{ route('pos.shift.receipts', $shift->id) }}" wire:navigate :title="$tr('فواتير الوردية', 'Shift receipts')" />
                                        @endcan
                                        @if ($shift->status !== ShiftState::Open && $shift->status !== ShiftState::Cancelled && $submission !== null)
                                            @can('shifts_cash_movements.print')
                                                <flux:button size="sm" variant="ghost" icon="printer" href="{{ route('pos.shift.print.thermal', $shift->id) }}" target="_blank" :title="$tr('طباعة حراري', 'Thermal print')" />
                                            @endcan
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="border-t border-zinc-200 px-4 py-3 dark:border-zinc-700">{{ $shifts->links() }}</div>
        @else
            <div class="flex flex-col items-center gap-3 p-10 text-center">
                <flux:icon name="clock" class="size-10 text-zinc-300" />
                <flux:heading>{{ $tr('لا توجد ورديات في هذه الفترة.', 'No shifts match these filters.') }}</flux:heading>
                <flux:button size="sm" variant="subtle" wire:click="applyPeriod('all')">{{ $tr('عرض كل الورديات', 'Show all shifts') }}</flux:button>
            </div>
        @endif
    </div>
</x-app.page>
