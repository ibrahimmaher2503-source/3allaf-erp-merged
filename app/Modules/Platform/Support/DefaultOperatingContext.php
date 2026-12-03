<?php

namespace App\Modules\Platform\Support;

use App\Models\User;
use App\Modules\Platform\Models\Branch;
use App\Modules\Platform\Models\Store;
use Illuminate\Validation\ValidationException;

final class DefaultOperatingContext
{
    public function branch(User $actor): ?Branch
    {
        return $this->only(
            Branch::query()->visibleTo($actor)->where('status', 'active')->orderBy('id')->limit(2)->get(),
        );
    }

    public function warehouse(User $actor): ?Store
    {
        return $this->store($actor, 'warehouse');
    }

    public function configuredWarehouse(User $actor, ?int $companyId = null, bool $requiresBranch = false): ?Store
    {
        return Store::query()
            ->visibleTo($actor)
            ->where('is_default_warehouse', true)
            ->where('type', 'warehouse')
            ->where('status', 'active')
            ->whereHas('company', fn ($company) => $company->where('status', 'active'))
            ->when($companyId !== null, fn ($query) => $query->where('company_id', $companyId))
            ->where(fn ($query) => $query
                ->when(! $requiresBranch, fn ($branches) => $branches->whereNull('branch_id'))
                ->orWhereHas('branch', fn ($branch) => $branch->where('status', 'active')))
            ->first();
    }

    public function requireConfiguredWarehouse(User $actor, string $field = 'store_id', ?int $companyId = null, bool $requiresBranch = false): Store
    {
        return $this->configuredWarehouse($actor, $companyId, $requiresBranch)
            ?? throw ValidationException::withMessages([$field => __('The default warehouse is unavailable for this operation.')]);
    }

    public function sellingOutlet(User $actor): ?Store
    {
        return $this->store($actor, 'selling');
    }

    private function store(User $actor, string $type): ?Store
    {
        return $this->only(
            Store::query()->visibleTo($actor)->where('status', 'active')->where('type', $type)->orderBy('id')->limit(2)->get(),
        );
    }

    private function only(\Illuminate\Support\Collection $records): Branch|Store|null
    {
        return $records->count() === 1 ? $records->first() : null;
    }
}
