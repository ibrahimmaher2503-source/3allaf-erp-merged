<?php

declare(strict_types=1);

namespace App\Modules\Retail\Support;

use App\Models\User;
use App\Modules\CashControl\Models\CashAccount;
use App\Modules\Platform\Models\Store;
use App\Modules\Retail\Models\PosShift;
use InvalidArgumentException;

/**
 * Resolves the active open POS drawer shift (and fallback single treasury cash account)
 * so cash receipts, supplier payments, and expenses automatically post through the POS drawer.
 */
final class ActivePosDrawerResolver
{
    public function resolveForCashOperation(User $actor, int $companyId, string $currencyCode, ?int $storeId = null, bool $lockForUpdate = false): ?PosShift
    {
        $currency = strtoupper(trim($currencyCode));
        $visibleStoreIds = Store::query()->visibleTo($actor)->where('company_id', $companyId)->pluck('id')->all();
        if ($visibleStoreIds === []) {
            return null;
        }
        if ($storeId !== null && ! in_array($storeId, $visibleStoreIds, true)) {
            return null;
        }

        $baseQuery = PosShift::query()
            ->select('pos_shifts.*')
            ->join('active_pos_shift_assignments', function ($join): void {
                $join->on('active_pos_shift_assignments.shift_id', '=', 'pos_shifts.id')
                    ->on('active_pos_shift_assignments.cash_drawer_id', '=', 'pos_shifts.cash_drawer_id');
            })
            ->open()
            ->where('pos_shifts.currency_code', $currency)
            ->when(
                $storeId !== null,
                fn ($query) => $query->where('pos_shifts.store_id', $storeId),
                fn ($query) => $query->whereIn('pos_shifts.store_id', $visibleStoreIds),
            );

        // Priority 1: actor's own active open shift on this store/company.
        $ownShiftQuery = (clone $baseQuery)
            ->where('pos_shifts.cashier_id', $actor->id)
            ->where('active_pos_shift_assignments.cashier_id', $actor->id)
            ->with(['cashDrawer', 'store']);
        if ($lockForUpdate) {
            $ownShiftQuery->lockForUpdate();
        }
        $ownShift = $ownShiftQuery->first();
        if ($ownShift !== null) {
            return $ownShift->status->acceptsActivity() ? $ownShift : null;
        }

        // Priority 2: single active open POS shift for the company/store (e.g. manager acting while cashier shift is open).
        $openIds = (clone $baseQuery)->orderBy('pos_shifts.id')->limit(2)->pluck('pos_shifts.id')->all();
        if (count($openIds) === 1) {
            $singleQuery = PosShift::query()->open()->whereKey($openIds[0])->with(['cashDrawer', 'store']);
            if ($lockForUpdate) {
                $singleQuery->lockForUpdate();
            }
            $shift = $singleQuery->first();

            return $shift !== null && $shift->status->acceptsActivity() ? $shift : null;
        }

        // Fallback if store-scoped search had no open shift but the company has exactly one active open POS shift.
        if ($storeId !== null) {
            return $this->resolveForCashOperation($actor, $companyId, $currency, null, $lockForUpdate);
        }

        return null;
    }

    /**
     * When no open POS shift exists, resolve the company's sole active cash safe if unique.
     */
    public function fallbackSingleCashAccount(int $companyId, string $currencyCode): ?CashAccount
    {
        $accounts = CashAccount::query()
            ->where('company_id', $companyId)
            ->where('type', 'cash')
            ->where('currency_code', strtoupper(trim($currencyCode)))
            ->where('status', 'active')
            ->orderBy('id')
            ->limit(2)
            ->get();

        return $accounts->count() === 1 ? $accounts->first() : null;
    }

    /**
     * CashMovement.amount is decimal(14,2); reject fractional sub-piasters when posting to a POS drawer
     * so document amounts and expected drawer totals match to the cent.
     *
     * @return numeric-string
     */
    public function drawerCentAmount(string $amount): string
    {
        $normalized = bcadd($amount, '0', 4);
        $rounded = bcadd($normalized, '0', 2);
        if (bccomp($normalized, $rounded, 4) !== 0) {
            throw new InvalidArgumentException(__('POS cash drawer transactions support at most 2 decimal places.'));
        }

        return $rounded;
    }
}
