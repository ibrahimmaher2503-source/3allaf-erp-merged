<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Queries;

use App\Models\User;
use App\Modules\CashControl\Models\CashAccount;
use App\Modules\CashControl\Models\CashTransaction;
use App\Modules\CashControl\Models\Expense;
use App\Modules\CashControl\Models\ExpenseCategory;
use App\Modules\Platform\Models\CashDrawer;
use App\Modules\Platform\Models\Company;
use App\Modules\Platform\Models\PaymentMethod;
use App\Modules\Platform\Models\Store;
use App\Modules\Retail\Models\CashMovement;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

final class ExpensesReport
{
    /** @var list<string> */
    public const SOURCES = [
        'expense',
        'shift_petty',
        'treasury_withdrawal',
        'shift_cash_out',
    ];

    /**
     * Batched, zero-N+1 unified expenses report covering:
     * 1) Categorized expenses (`expenses`)
     * 2) POS drawer petty disbursements (`cash_movements` with `petty_disbursement`)
     * 3) Treasury / bank manual withdrawals (`cash_transactions`, excluding `Expense::class` links & reversals)
     * 4) Other POS drawer cash-outs (`cash_movements` with `cash_out`)
     *
     * Internal transfers (`safe_deposit`, `transfer_out`, `transfer_in`, `float_adjustment`) and supplier payments are excluded.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function build(User $actor, array $filters = []): array
    {
        abort_unless(
            $actor->can('dashboard_reports.view') && $actor->can('shifts_cash_movements.view'),
            403
        );

        [$fromDate, $toDate] = $this->normalizeDateRange(
            isset($filters['from']) ? (string) $filters['from'] : null,
            isset($filters['to']) ? (string) $filters['to'] : null,
        );

        $sourceFilter = in_array((string) ($filters['source'] ?? 'all'), [...self::SOURCES, 'all'], true)
            ? (string) ($filters['source'] ?? 'all')
            : 'all';
        $categoryFilter = trim((string) ($filters['category_key'] ?? ''));
        $accountFilter = trim((string) ($filters['cash_account_id'] ?? ''));
        $userFilter = trim((string) ($filters['user_id'] ?? ''));
        $searchFilter = mb_strtolower(trim((string) ($filters['search'] ?? '')));

        $visibleStoreIds = Store::query()->visibleTo($actor)->pluck('id')->all();
        $visibleCompanyIds = $visibleStoreIds === []
            ? []
            : Store::query()->whereIn('id', $visibleStoreIds)->pluck('company_id')->unique()->values()->all();

        $visibleAccounts = $visibleCompanyIds === []
            ? collect()
            : CashAccount::query()
                ->whereIn('company_id', $visibleCompanyIds)
                ->orderBy('name_ar')
                ->get(['id', 'company_id', 'code', 'name_ar', 'name_en', 'type', 'currency_code', 'status']);
        $visibleAccountIds = $visibleAccounts->pluck('id')->all();

        $visibleDrawers = $visibleStoreIds === []
            ? collect()
            : CashDrawer::query()
                ->whereIn('store_id', $visibleStoreIds)
                ->where('status', 'active')
                ->orderBy('name_ar')
                ->get(['id', 'company_id', 'store_id', 'code', 'name_ar', 'name_en']);

        $categories = $visibleCompanyIds === []
            ? collect()
            : ExpenseCategory::query()
                ->whereIn('company_id', $visibleCompanyIds)
                ->orderBy('name_ar')
                ->get(['id', 'company_id', 'code', 'name_ar', 'name_en', 'active']);

        $companies = $visibleCompanyIds === []
            ? collect()
            : Company::query()
                ->whereIn('id', $visibleCompanyIds)
                ->where('status', 'active')
                ->orderBy('name_ar')
                ->get(['id', 'name_ar', 'name_en', 'currency_code']);

        $paymentMethods = PaymentMethod::query()
            ->where('status', 'active')
            ->orderBy('name_ar')
            ->get(['id', 'code', 'name_ar', 'name_en', 'type']);

        // Source 1: Categorized general expenses (`expenses`)
        $expenseRecords = $visibleCompanyIds === []
            ? collect()
            : Expense::query()
                ->with(['category', 'cashAccount', 'shift.cashDrawer', 'paymentMethod', 'creator'])
                ->whereIn('company_id', $visibleCompanyIds)
                ->where('status', 'approved')
                ->when($fromDate !== null, fn (Builder $q) => $q->where('expense_date', '>=', $fromDate))
                ->when($toDate !== null, fn (Builder $q) => $q->where('expense_date', '<=', $toDate))
                ->get();

        // Source 2 & 4: POS drawer disbursements (`petty_disbursement` & `cash_out`)
        $movementRecords = $visibleStoreIds === []
            ? collect()
            : CashMovement::query()
                ->with(['cashDrawer', 'store', 'branch', 'creator'])
                ->whereIn('store_id', $visibleStoreIds)
                ->whereIn('movement_type', [
                    CashMovement::TYPE_PETTY_DISBURSEMENT,
                    CashMovement::TYPE_CASH_OUT,
                ])
                ->when($fromDate !== null, fn (Builder $q) => $q->whereRaw('DATE(created_at) >= ?', [$fromDate]))
                ->when($toDate !== null, fn (Builder $q) => $q->whereRaw('DATE(created_at) <= ?', [$toDate]))
                ->get();

        // Source 3: Treasury/bank withdrawals (`cash_transactions`) excluding `Expense::class` links (prevent double-count) & reversals
        $transactionRecords = $visibleAccountIds === []
            ? collect()
            : CashTransaction::query()
                ->with(['cashAccount', 'creator'])
                ->whereIn('cash_account_id', $visibleAccountIds)
                ->whereNull('reversal_of_id')
                ->whereDoesntHave('reversal')
                ->where('amount', '<', 0)
                ->where(function (Builder $q): void {
                    $q->where('transaction_type', 'manual_withdrawal')
                        ->orWhere(function (Builder $inner): void {
                            $inner->where('transaction_type', 'expense')
                                ->whereNull('source_type');
                        });
                })
                ->when($fromDate !== null, fn (Builder $q) => $q->where('transaction_date', '>=', $fromDate))
                ->when($toDate !== null, fn (Builder $q) => $q->where('transaction_date', '<=', $toDate))
                ->get();

        // Batch-load approver names in 1 query (prevent lazy loading)
        $approverIds = collect()
            ->merge($expenseRecords->pluck('approved_by'))
            ->merge($movementRecords->pluck('approved_by'))
            ->filter()
            ->unique()
            ->values()
            ->all();
        $approverNames = $approverIds === []
            ? collect()
            : User::query()->whereIn('id', $approverIds)->pluck('name', 'id');

        $allEntries = [];

        foreach ($expenseRecords as $expense) {
            $dateStr = $expense->expense_date?->toDateString() ?? $expense->created_at?->toDateString() ?? '';
            $catAr = (string) ($expense->category?->name_ar ?: 'مصروف عام');
            $catEn = (string) ($expense->category?->name_en ?: $catAr);
            $accAr = $expense->cashAccount?->name_ar;
            $accEn = $expense->cashAccount?->name_en ?: $accAr;
            $pmAr = $expense->paymentMethod?->name_ar;
            $pmEn = $expense->paymentMethod?->name_en ?: $pmAr;

            $drawerAr = null;
            $drawerEn = null;
            $shiftId = null;
            if ($expense->shift_id !== null) {
                $shiftId = (int) $expense->shift_id;
                $drawer = $expense->shift?->cashDrawer;
                $drawerAr = $drawer ? ($drawer->name_ar ?: ('درج #'.$drawer->id)) : ('درج #'.($expense->shift?->cash_drawer_id ?? $shiftId));
                $drawerEn = $drawer ? ($drawer->name_en ?: $drawerAr) : $drawerAr;
                $channelKey = 'drawer:'.($expense->shift?->cash_drawer_id ?? $shiftId);
                $channelAr = $drawerAr.' · وردية #'.$shiftId;
                $channelEn = $drawerEn.' · Shift #'.$shiftId;
                $channelKind = 'drawer';
            } else {
                $channelKey = $expense->cash_account_id !== null
                    ? 'acc:'.$expense->cash_account_id
                    : ($expense->payment_method_id !== null ? 'pm:'.$expense->payment_method_id : 'unspecified');
                $channelAr = $accAr ?? ($pmAr ?? 'مصروف مسجل (بدون حساب محدد)');
                $channelEn = $accEn ?? ($pmEn ?? 'Recorded expense (no cash account)');
                $channelKind = $expense->cash_account_id !== null ? 'treasury' : 'payment_method';
            }

            $allEntries[] = [
                'entry_key' => 'exp:'.$expense->id,
                'source' => 'expense',
                'date' => $dateStr,
                'timestamp' => $expense->created_at?->format('Y-m-d H:i:s') ?? ($dateStr.' 00:00:00'),
                'time_display' => $expense->created_at?->format('H:i') ?? '—',
                'amount' => bcadd((string) $expense->amount, '0', 4),
                'category_key' => 'cat:'.$expense->expense_category_id,
                'category_id' => (int) $expense->expense_category_id,
                'category_ar' => $catAr,
                'category_en' => $catEn,
                'description' => (string) $expense->description,
                'reference' => (string) ($expense->reference ?? ''),
                'cash_account_id' => $expense->cash_account_id !== null ? (int) $expense->cash_account_id : null,
                'account_ar' => $accAr,
                'account_en' => $accEn,
                'payment_method_ar' => $pmAr,
                'payment_method_en' => $pmEn,
                'drawer_ar' => $drawerAr,
                'drawer_en' => $drawerEn,
                'shift_id' => $shiftId,
                'channel_key' => $channelKey,
                'channel_ar' => $channelAr,
                'channel_en' => $channelEn,
                'channel_kind' => $channelKind,
                'user_id' => (int) $expense->created_by,
                'user_name' => (string) ($expense->creator?->name ?? '—'),
                'approver_name' => $expense->approved_by ? (string) ($approverNames[$expense->approved_by] ?? '—') : null,
                'approved_at' => $expense->approved_at?->format('Y-m-d H:i'),
            ];
        }

        foreach ($movementRecords as $movement) {
            $isPetty = $movement->movement_type === CashMovement::TYPE_PETTY_DISBURSEMENT;
            $source = $isPetty ? 'shift_petty' : 'shift_cash_out';
            $dateStr = $movement->created_at?->toDateString() ?? '';
            $amt = ltrim(bcadd((string) $movement->amount, '0', 4), '-');
            if (bccomp($amt, '0', 4) <= 0) {
                continue;
            }
            $drawerAr = (string) ($movement->cashDrawer?->name_ar ?: ('درج #'.$movement->cash_drawer_id));
            $drawerEn = (string) ($movement->cashDrawer?->name_en ?: $drawerAr);

            $allEntries[] = [
                'entry_key' => 'cm:'.$movement->id,
                'source' => $source,
                'date' => $dateStr,
                'timestamp' => $movement->created_at?->format('Y-m-d H:i:s') ?? ($dateStr.' 00:00:00'),
                'time_display' => $movement->created_at?->format('H:i') ?? '—',
                'amount' => $amt,
                'category_key' => 'src:'.$source,
                'category_id' => null,
                'category_ar' => $isPetty ? 'نثريات درج الكاشير' : 'سحب نقدي من درج الكاشير',
                'category_en' => $isPetty ? 'POS Drawer Petty Expense' : 'POS Drawer Cash Out',
                'description' => (string) $movement->reason,
                'reference' => (string) ($movement->reference ?? ''),
                'cash_account_id' => null,
                'account_ar' => null,
                'account_en' => null,
                'payment_method_ar' => null,
                'payment_method_en' => null,
                'drawer_ar' => $drawerAr,
                'drawer_en' => $drawerEn,
                'shift_id' => (int) $movement->shift_id,
                'channel_key' => 'drawer:'.$movement->cash_drawer_id,
                'channel_ar' => $drawerAr,
                'channel_en' => $drawerEn,
                'channel_kind' => 'drawer',
                'user_id' => (int) $movement->created_by,
                'user_name' => (string) ($movement->creator?->name ?? '—'),
                'approver_name' => $movement->approved_by ? (string) ($approverNames[$movement->approved_by] ?? '—') : null,
                'approved_at' => $movement->approved_at?->format('Y-m-d H:i'),
            ];
        }

        foreach ($transactionRecords as $tx) {
            $dateStr = $tx->transaction_date?->toDateString() ?? $tx->created_at?->toDateString() ?? '';
            $amt = ltrim(bcadd((string) $tx->amount, '0', 4), '-');
            if (bccomp($amt, '0', 4) <= 0) {
                continue;
            }
            $accAr = (string) ($tx->cashAccount?->name_ar ?: ('خزينة #'.$tx->cash_account_id));
            $accEn = (string) ($tx->cashAccount?->name_en ?: $accAr);

            $allEntries[] = [
                'entry_key' => 'ct:'.$tx->id,
                'source' => 'treasury_withdrawal',
                'date' => $dateStr,
                'timestamp' => $tx->created_at?->format('Y-m-d H:i:s') ?? ($dateStr.' 00:00:00'),
                'time_display' => $tx->created_at?->format('H:i') ?? '—',
                'amount' => $amt,
                'category_key' => 'src:treasury_withdrawal',
                'category_id' => null,
                'category_ar' => 'سحب / مصروف من الخزينة',
                'category_en' => 'Treasury / Bank Withdrawal',
                'description' => (string) $tx->description,
                'reference' => (string) ($tx->reference ?? ''),
                'cash_account_id' => (int) $tx->cash_account_id,
                'account_ar' => $accAr,
                'account_en' => $accEn,
                'payment_method_ar' => null,
                'payment_method_en' => null,
                'drawer_ar' => null,
                'drawer_en' => null,
                'shift_id' => null,
                'channel_key' => 'acc:'.$tx->cash_account_id,
                'channel_ar' => $accAr,
                'channel_en' => $accEn,
                'channel_kind' => 'treasury',
                'user_id' => (int) $tx->created_by,
                'user_name' => (string) ($tx->creator?->name ?? '—'),
                'approver_name' => null,
                'approved_at' => $tx->created_at?->format('Y-m-d H:i'),
            ];
        }

        // Source totals (across date window before source/category/search narrowing)
        $sourceTotals = [
            'grand_total' => '0.0000',
            'grand_count' => 0,
            'daily_average' => '0.0000',
            'expense' => ['total' => '0.0000', 'count' => 0],
            'shift_petty' => ['total' => '0.0000', 'count' => 0],
            'treasury_withdrawal' => ['total' => '0.0000', 'count' => 0],
            'shift_cash_out' => ['total' => '0.0000', 'count' => 0],
        ];
        $distinctDates = [];

        foreach ($allEntries as $entry) {
            $src = $entry['source'];
            $sourceTotals['grand_total'] = bcadd($sourceTotals['grand_total'], $entry['amount'], 4);
            $sourceTotals['grand_count']++;
            $sourceTotals[$src]['total'] = bcadd($sourceTotals[$src]['total'], $entry['amount'], 4);
            $sourceTotals[$src]['count']++;
            if ($entry['date'] !== '') {
                $distinctDates[$entry['date']] = true;
            }
        }

        if ($fromDate !== null && $toDate !== null) {
            $daysCount = max(1, (int) Carbon::parse($fromDate)->diffInDays(Carbon::parse($toDate)) + 1);
        } else {
            $daysCount = max(1, count($distinctDates));
        }
        $sourceTotals['daily_average'] = bcdiv($sourceTotals['grand_total'], (string) $daysCount, 4);

        // User options present in entries
        $userOptionsMap = [];
        foreach ($allEntries as $entry) {
            $userOptionsMap[$entry['user_id']] = $entry['user_name'];
        }
        asort($userOptionsMap);

        // Apply active filters
        $filtered = array_values(array_filter($allEntries, function (array $entry) use ($sourceFilter, $categoryFilter, $accountFilter, $userFilter, $searchFilter): bool {
            if ($sourceFilter !== 'all' && $entry['source'] !== $sourceFilter) {
                return false;
            }
            if ($categoryFilter !== '' && $entry['category_key'] !== $categoryFilter) {
                return false;
            }
            if ($accountFilter !== '') {
                if (str_starts_with($accountFilter, 'drawer:')) {
                    if ($entry['channel_key'] !== $accountFilter) {
                        return false;
                    }
                } else {
                    $accId = str_starts_with($accountFilter, 'acc:') ? substr($accountFilter, 4) : $accountFilter;
                    if ((string) ($entry['cash_account_id'] ?? '') !== $accId) {
                        return false;
                    }
                }
            }
            if ($userFilter !== '' && (string) $entry['user_id'] !== $userFilter) {
                return false;
            }
            if ($searchFilter !== '') {
                $haystack = mb_strtolower(implode(' ', array_filter([
                    $entry['description'],
                    $entry['reference'],
                    $entry['category_ar'],
                    $entry['category_en'],
                    $entry['channel_ar'],
                    $entry['channel_en'],
                    $entry['user_name'],
                    $entry['shift_id'] !== null ? '#'.$entry['shift_id'] : null,
                ])));
                if (! str_contains($haystack, $searchFilter)) {
                    return false;
                }
            }

            return true;
        }));

        // Sort newest first
        usort($filtered, static function (array $a, array $b): int {
            $d = strcmp($b['date'], $a['date']);
            if ($d !== 0) {
                return $d;
            }
            $ts = strcmp($b['timestamp'], $a['timestamp']);
            if ($ts !== 0) {
                return $ts;
            }

            return strcmp($b['entry_key'], $a['entry_key']);
        });

        // Filtered aggregates + breakdowns
        $filteredTotal = '0.0000';
        $maxEntry = null;
        $byCategory = [];
        $byChannel = [];
        $byUser = [];
        $byDay = [];

        foreach ($filtered as $entry) {
            $amt = $entry['amount'];
            $filteredTotal = bcadd($filteredTotal, $amt, 4);

            if ($maxEntry === null || bccomp($amt, $maxEntry['amount'], 4) > 0) {
                $maxEntry = $entry;
            }

            $cKey = $entry['category_key'];
            if (! isset($byCategory[$cKey])) {
                $byCategory[$cKey] = [
                    'key' => $cKey,
                    'source' => $entry['source'],
                    'label_ar' => $entry['category_ar'],
                    'label_en' => $entry['category_en'],
                    'total' => '0.0000',
                    'count' => 0,
                ];
            }
            $byCategory[$cKey]['total'] = bcadd($byCategory[$cKey]['total'], $amt, 4);
            $byCategory[$cKey]['count']++;

            $chKey = $entry['channel_key'];
            if (! isset($byChannel[$chKey])) {
                $byChannel[$chKey] = [
                    'key' => $chKey,
                    'kind' => $entry['channel_kind'],
                    'label_ar' => $entry['channel_ar'],
                    'label_en' => $entry['channel_en'],
                    'total' => '0.0000',
                    'count' => 0,
                ];
            }
            $byChannel[$chKey]['total'] = bcadd($byChannel[$chKey]['total'], $amt, 4);
            $byChannel[$chKey]['count']++;

            $uKey = $entry['user_id'];
            if (! isset($byUser[$uKey])) {
                $byUser[$uKey] = [
                    'user_id' => $uKey,
                    'name' => $entry['user_name'],
                    'total' => '0.0000',
                    'count' => 0,
                ];
            }
            $byUser[$uKey]['total'] = bcadd($byUser[$uKey]['total'], $amt, 4);
            $byUser[$uKey]['count']++;

            $day = $entry['date'];
            if (! isset($byDay[$day])) {
                $byDay[$day] = [
                    'date' => $day,
                    'count' => 0,
                    'expense' => '0.0000',
                    'shift_petty' => '0.0000',
                    'treasury_withdrawal' => '0.0000',
                    'shift_cash_out' => '0.0000',
                    'total' => '0.0000',
                ];
            }
            $byDay[$day]['count']++;
            $byDay[$day][$entry['source']] = bcadd($byDay[$day][$entry['source']], $amt, 4);
            $byDay[$day]['total'] = bcadd($byDay[$day]['total'], $amt, 4);
        }

        $withShareAndSort = static function (array $items) use ($filteredTotal): array {
            $list = array_values($items);
            usort($list, static fn (array $a, array $b): int => bccomp($b['total'], $a['total'], 4));
            $totalFloat = (float) $filteredTotal;
            foreach ($list as &$item) {
                $item['share_pct'] = $totalFloat > 0 ? round(((float) $item['total'] / $totalFloat) * 100, 1) : 0.0;
            }
            unset($item);

            return $list;
        };

        $byDayList = array_values($byDay);
        usort($byDayList, static fn (array $a, array $b): int => strcmp($b['date'], $a['date']));

        return [
            'source_totals' => $sourceTotals,
            'filtered_total' => $filteredTotal,
            'filtered_count' => count($filtered),
            'max_entry' => $maxEntry,
            'entries' => $filtered,
            'by_category' => $withShareAndSort($byCategory),
            'by_channel' => $withShareAndSort($byChannel),
            'by_user' => $withShareAndSort($byUser),
            'by_day' => $byDayList,
            'options' => [
                'categories' => $categories,
                'cash_accounts' => $visibleAccounts,
                'cash_drawers' => $visibleDrawers,
                'users' => $userOptionsMap,
                'payment_methods' => $paymentMethods,
                'companies' => $companies,
            ],
        ];
    }

    /** @return array{0: ?string, 1: ?string} */
    private function normalizeDateRange(?string $fromDate, ?string $toDate): array
    {
        $from = trim((string) $fromDate);
        $to = trim((string) $toDate);
        $from = $from !== '' ? $from : null;
        $to = $to !== '' ? $to : null;

        if ($from !== null && $to !== null && $from > $to) {
            return [$to, $from];
        }

        return [$from, $to];
    }
}
