<?php

declare(strict_types=1);

namespace App\Modules\Purchasing\Support;

use App\Models\User;
use App\Modules\Platform\Models\Store;

final class DefaultReceivingWarehouse
{
    public function resolve(User $actor, ?int $companyId = null, ?int $branchId = null, bool $requiresBranch = false): ?Store
    {
        $warehouses = Store::query()
            ->visibleTo($actor)
            ->where('status', 'active')
            ->where('type', 'warehouse')
            ->when($companyId !== null, fn ($builder) => $builder->where('company_id', $companyId))
            ->when($branchId !== null, fn ($builder) => $builder->where('branch_id', $branchId))
            ->when($requiresBranch, fn ($builder) => $builder->whereHas('branch', fn ($branch) => $branch->where('status', 'active')))
            ->orderByDesc('is_default_warehouse')
            ->orderBy('id')
            ->limit(2)
            ->get();

        $warehouse = $warehouses->first();

        return $warehouse?->is_default_warehouse || $warehouses->count() === 1 ? $warehouse : null;
    }
}
