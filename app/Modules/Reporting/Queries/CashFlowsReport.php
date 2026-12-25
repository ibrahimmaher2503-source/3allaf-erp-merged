<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Queries;

use App\Models\User;
use App\Modules\CashControl\Models\CashAccount;
use App\Modules\CashControl\Models\CashTransaction;
use App\Modules\Platform\Models\CashDrawer;
use App\Modules\Platform\Models\Store;
use App\Modules\Retail\Models\CashMovement;
use Illuminate\Database\Eloquent\Builder;

final class CashFlowsReport
{
    /** @var list<string> */
    public const DIRECTIONS = [
        'deposit',
        'withdrawal',
    ];

    /** @var list<string> */
    public const SOURCES = [
        'treasury_deposit',
        'shift_cash_in',
        'treasury_withdrawal',
        'shift_cash_out',
    ];

    /**
     * Batched, zero-N+1 standalone cash withdrawals & deposits report covering:
     * 1) Treasury / bank manual deposits & withdrawals (`cash_transactions`: `manual_deposit`, `manual_withdrawal`,
     *    excluding reversals and reversed entries)
     * 2) POS drawer manual cash-ins & cash-outs (`cash_movements`: `cash_in`, `cash_out`,
     *    excluding `POS-CHANGE-DEBT%` customer debt change movements and their reversals)
     *
     * Operating expenses (`expenses`, `petty_disbursement`), internal transfers (`safe_deposit`,
     * `transfer_out`, `transfer_in`, `float_adjustment`), and customer/supplier settlements are excluded.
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

        $directionFilter = in_array((string) ($filters['direction'] ?? 'all'), [...self::DIRECTIONS, 'all'], true)
            ? (string) ($filters['direction'] ?? 'all')
            : 'all';
        $sourceFilter = in_array((string) ($filters['source'] ?? 'all'), [...self::SOURCES, 'all'], true)
            ? (string) ($filters['source'] ?? 'all')
            : 'all';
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

        // Source 1: Treasury / bank manual deposits & withdrawals
        $transactionRecords = $visibleAccountIds === []
            ? collect()
            : CashTransaction::query()
                ->with(['cashAccount', 'creator'])
                ->whereIn('cash_account_id', $visibleAccountIds)
                ->whereNull('reversal_of_id')
                ->whereDoesntHave('reversal')
                ->whereIn('transaction_type', ['manual_deposit', 'manual_withdrawal'])
                ->when($fromDate !== null, fn (Builder $q) => $q->where('transaction_date', '>=', $fromDate))
                ->when($toDate !== null, fn (Builder $q) => $q->where('transaction_date', '<=', $toDate))
                ->get();

        // Source 2: POS drawer manual cash-ins & cash-outs (excluding POS change-as-debt movements & reversals)
        $movementRecords = $visibleStoreIds === []
            ? collect()
            : CashMovement::query()
                ->with(['cashDrawer', 'store', 'branch', 'creator'])
                ->whereIn('store_id', $visibleStoreIds)
                ->whereIn('movement_type', [
                    CashMovement::TYPE_CASH_IN,
                    CashMovement::TYPE_CASH_OUT,
                ])
                ->where(function (Builder $q): void {
                    $q->whereNull('idempotency_key')
                        ->orWhere('idempotency_key', 'not like', 'POS-CHANGE-DEBT%');
                })
                ->when($fromDate !== null, fn (Builder $q) => $q->whereRaw('DATE(created_at) >= ?', [$fromDate]))
                ->when($toDate !== null, fn (Builder $q) => $q->whereRaw('DATE(created_at) <= ?', [$toDate]))
                ->get();

        // Batch-load approver names for cash movements in 1 query
        $approverIds = $movementRecords->pluck('approved_by')->filter()->unique()->values()->all();
        $approverNames = $approverIds === []
            ? collect()
            : User::query()->whereIn('id', $approverIds)->pluck('name', 'id');

        $allEntries = [];

        foreach ($transactionRecords as $tx) {
            $rawAmount = bcadd((string) $tx->amount, '0', 4);
            $isDeposit = $tx->transaction_type === 'manual_deposit';
            if ($isDeposit && bccomp($rawAmount, '0', 4) <= 0) {
                continue;
            }
            if (! $isDeposit && bccomp($rawAmount, '0', 4) >= 0) {
                continue;
            }

            $dateStr = $tx->transaction_date?->toDateString() ?? $tx->created_at?->toDateString() ?? '';
            $amt = ltrim($rawAmount, '-');
            $signed = $isDeposit ? $amt : '-'.$amt;
            $accAr = (string) ($tx->cashAccount?->name_ar ?: ('خزينة #'.$tx->cash_account_id));
            $accEn = (string) ($tx->cashAccount?->name_en ?: $accAr);

            $allEntries[] = [
                'entry_key' => 'ct:'.$tx->id,
                'direction' => $isDeposit ? 'deposit' : 'withdrawal',
                'source' => $isDeposit ? 'treasury_deposit' : 'treasury_withdrawal',
                'date' => $dateStr,
                'timestamp' => $tx->created_at?->format('Y-m-d H:i:s') ?? ($dateStr.' 00:00:00'),
                'time_display' => $tx->created_at?->format('H:i') ?? '—',
                'amount' => $amt,
                'signed_amount' => $signed,
                'description' => (string) $tx->description,
                'reference' => (string) ($tx->reference ?? ''),
                'cash_account_id' => (int) $tx->cash_account_id,
                'account_ar' => $accAr,
                'account_en' => $accEn,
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

        foreach ($movementRecords as $movement) {
            $rawAmount = bcadd((string) $movement->amount, '0', 4);
            $amt = ltrim($rawAmount, '-');
            if (bccomp($amt, '0', 4) <= 0) {
                continue;
            }
            $isDeposit = $movement->movement_type === CashMovement::TYPE_CASH_IN;
            $signed = $isDeposit ? $amt : '-'.$amt;
            $dateStr = $movement->created_at?->toDateString() ?? '';
            $drawerAr = (string) ($movement->cashDrawer?->name_ar ?: ('درج #'.$movement->cash_drawer_id));
            $drawerEn = (string) ($movement->cashDrawer?->name_en ?: $drawerAr);

            $allEntries[] = [
                'entry_key' => 'cm:'.$movement->id,
                'direction' => $isDeposit ? 'deposit' : 'withdrawal',
                'source' => $isDeposit ? 'shift_cash_in' : 'shift_cash_out',
                'date' => $dateStr,
                'timestamp' => $movement->created_at?->format('Y-m-d H:i:s') ?? ($dateStr.' 00:00:00'),
                'time_display' => $movement->created_at?->format('H:i') ?? '—',
                'amount' => $amt,
                'signed_amount' => $signed,
                'description' => (string) $movement->reason,
                'reference' => (string) ($movement->reference ?? ''),
                'cash_account_id' => null,
                'account_ar' => null,
                'account_en' => null,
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

        // Totals across date window (before direction/source/account/user/search narrowing)
        $totals = [
            'total_deposits' => '0.0000',
            'deposit_count' => 0,
            'total_withdrawals' => '0.0000',
            'withdrawal_count' => 0,
            'net_flow' => '0.0000',
            'total_count' => 0,
            'treasury_deposit' => ['total' => '0.0000', 'count' => 0],
            'shift_cash_in' => ['total' => '0.0000', 'count' => 0],
            'treasury_withdrawal' => ['total' => '0.0000', 'count' => 0],
            'shift_cash_out' => ['total' => '0.0000', 'count' => 0],
        ];

        foreach ($allEntries as $entry) {
            $src = $entry['source'];
            $amt = $entry['amount'];
            $totals['total_count']++;
            $totals[$src]['total'] = bcadd($totals[$src]['total'], $amt, 4);
            $totals[$src]['count']++;

            if ($entry['direction'] === 'deposit') {
                $totals['total_deposits'] = bcadd($totals['total_deposits'], $amt, 4);
                $totals['deposit_count']++;
            } else {
                $totals['total_withdrawals'] = bcadd($totals['total_withdrawals'], $amt, 4);
                $totals['withdrawal_count']++;
            }
        }
        $totals['net_flow'] = bcsub($totals['total_deposits'], $totals['total_withdrawals'], 4);

        // User options present in entries
        $userOptionsMap = [];
        foreach ($allEntries as $entry) {
            $userOptionsMap[$entry['user_id']] = $entry['user_name'];
        }
        asort($userOptionsMap);

        // Apply active filters
        $filtered = array_values(array_filter($allEntries, function (array $entry) use ($directionFilter, $sourceFilter, $accountFilter, $userFilter, $searchFilter): bool {
            if ($directionFilter !== 'all' && $entry['direction'] !== $directionFilter) {
                return false;
            }
            if ($sourceFilter !== 'all' && $entry['source'] !== $sourceFilter) {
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
        $filteredDeposits = '0.0000';
        $filteredWithdrawals = '0.0000';
        $byChannel = [];
        $byUser = [];
        $byDay = [];

        foreach ($filtered as $entry) {
            $amt = $entry['amount'];
            $isDeposit = $entry['direction'] === 'deposit';

            if ($isDeposit) {
                $filteredDeposits = bcadd($filteredDeposits, $amt, 4);
            } else {
                $filteredWithdrawals = bcadd($filteredWithdrawals, $amt, 4);
            }

            $chKey = $entry['channel_key'];
            if (! isset($byChannel[$chKey])) {
                $byChannel[$chKey] = [
                    'key' => $chKey,
                    'kind' => $entry['channel_kind'],
                    'label_ar' => $entry['channel_ar'],
                    'label_en' => $entry['channel_en'],
                    'deposits' => '0.0000',
                    'withdrawals' => '0.0000',
                    'net' => '0.0000',
                    'count' => 0,
                ];
            }
            if ($isDeposit) {
                $byChannel[$chKey]['deposits'] = bcadd($byChannel[$chKey]['deposits'], $amt, 4);
            } else {
                $byChannel[$chKey]['withdrawals'] = bcadd($byChannel[$chKey]['withdrawals'], $amt, 4);
            }
            $byChannel[$chKey]['net'] = bcsub($byChannel[$chKey]['deposits'], $byChannel[$chKey]['withdrawals'], 4);
            $byChannel[$chKey]['count']++;

            $uKey = $entry['user_id'];
            if (! isset($byUser[$uKey])) {
                $byUser[$uKey] = [
                    'user_id' => $uKey,
                    'name' => $entry['user_name'],
                    'deposits' => '0.0000',
                    'withdrawals' => '0.0000',
                    'net' => '0.0000',
                    'count' => 0,
                ];
            }
            if ($isDeposit) {
                $byUser[$uKey]['deposits'] = bcadd($byUser[$uKey]['deposits'], $amt, 4);
            } else {
                $byUser[$uKey]['withdrawals'] = bcadd($byUser[$uKey]['withdrawals'], $amt, 4);
            }
            $byUser[$uKey]['net'] = bcsub($byUser[$uKey]['deposits'], $byUser[$uKey]['withdrawals'], 4);
            $byUser[$uKey]['count']++;

            $day = $entry['date'];
            if (! isset($byDay[$day])) {
                $byDay[$day] = [
                    'date' => $day,
                    'count' => 0,
                    'treasury_deposit' => '0.0000',
                    'shift_cash_in' => '0.0000',
                    'treasury_withdrawal' => '0.0000',
                    'shift_cash_out' => '0.0000',
                    'total_deposits' => '0.0000',
                    'total_withdrawals' => '0.0000',
                    'net' => '0.0000',
                ];
            }
            $byDay[$day]['count']++;
            $byDay[$day][$entry['source']] = bcadd($byDay[$day][$entry['source']], $amt, 4);
            if ($isDeposit) {
                $byDay[$day]['total_deposits'] = bcadd($byDay[$day]['total_deposits'], $amt, 4);
            } else {
                $byDay[$day]['total_withdrawals'] = bcadd($byDay[$day]['total_withdrawals'], $amt, 4);
            }
            $byDay[$day]['net'] = bcsub($byDay[$day]['total_deposits'], $byDay[$day]['total_withdrawals'], 4);
        }

        $sortByVolume = static function (array $items): array {
            $list = array_values($items);
            usort($list, static function (array $a, array $b): int {
                $volA = bcadd($a['deposits'], $a['withdrawals'], 4);
                $volB = bcadd($b['deposits'], $b['withdrawals'], 4);

                return bccomp($volB, $volA, 4);
            });

            return $list;
        };

        $byDayList = array_values($byDay);
        usort($byDayList, static fn (array $a, array $b): int => strcmp($b['date'], $a['date']));

        return [
            'totals' => $totals,
            'filtered_deposits' => $filteredDeposits,
            'filtered_withdrawals' => $filteredWithdrawals,
            'filtered_net' => bcsub($filteredDeposits, $filteredWithdrawals, 4),
            'filtered_count' => count($filtered),
            'entries' => $filtered,
            'by_channel' => $sortByVolume($byChannel),
            'by_user' => $sortByVolume($byUser),
            'by_day' => $byDayList,
            'options' => [
                'cash_accounts' => $visibleAccounts,
                'cash_drawers' => $visibleDrawers,
                'users' => $userOptionsMap,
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
