<?php

declare(strict_types=1);

namespace App\Modules\Retail\Support;

use App\Modules\Platform\Models\Store;
use InvalidArgumentException;

final class PosStockLocation
{
    /**
     * The outlet must already have passed POS authorization. That authorization covers
     * merchandise operations in the configured warehouse of the same company.
     */
    public function resolve(Store $outlet, bool $lock = false): ?Store
    {
        $warehouse = Store::query()->where('is_default_warehouse', true)
            ->when($lock, fn ($query) => $query->sharedLock())->first();
        if ($warehouse === null) {
            return $outlet;
        }

        if ($warehouse->company_id === null || (int) $warehouse->company_id !== (int) $outlet->company_id
            || $warehouse->type !== 'warehouse' || $warehouse->status !== 'active'
            || $warehouse->company?->status !== 'active'
            || ($warehouse->branch_id !== null && $warehouse->branch?->status !== 'active')) {
            return null;
        }

        return $warehouse;
    }

    public function requireFor(Store $outlet, bool $lock = false): Store
    {
        return $this->resolve($outlet, $lock)
            ?? throw new InvalidArgumentException(__('The default warehouse is unavailable for this selling outlet.'));
    }
}
