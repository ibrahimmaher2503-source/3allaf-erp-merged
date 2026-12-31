<?php

namespace App\Modules\Platform\Models;

use App\Models\User;
use App\Modules\Pricing\Models\PriceList;
use Database\Factories\StoreFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Store extends Model
{
    use HasFactory;

    protected static function newFactory(): Factory
    {
        return StoreFactory::new();
    }

    protected $fillable = [
        'company_id',
        'branch_id',
        'price_list_id',
        'code',
        'type',
        'name_ar',
        'name_en',
        'status',
        'allows_negative_stock',
        'is_default_warehouse',
        'policy_notes',
    ];

    protected $casts = [
        'allows_negative_stock' => 'boolean',
        'is_default_warehouse' => 'boolean',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function priceList(): BelongsTo
    {
        return $this->belongsTo(PriceList::class);
    }

    public function sellingStoreMappings(): HasMany
    {
        return $this->hasMany(BranchSellingStore::class);
    }

    public function cashDrawers(): HasMany
    {
        return $this->hasMany(CashDrawer::class);
    }

    public function scopeActiveSellingOutlet(Builder $query): Builder
    {
        return $query->where('type', 'selling')->where('status', 'active')
            ->whereHas('branch', fn (Builder $branch) => $branch->where('status', 'active')
                ->whereColumn('branches.company_id', 'stores.company_id'))
            ->whereHas('company', fn (Builder $company) => $company->where('status', 'active'));
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->canBypassApproval()) {
            return $query->whereIn('company_id', $user->operationalCompanyIds());
        }

        if ($user->hasGlobalApplicationAccess()) {
            return $query;
        }

        return $query->where(function (Builder $scope) use ($user): void {
            $scope->whereIn('id', $user->storeScopes()->where('status', 'active')->select('store_id'))
                ->orWhereIn('branch_id', $user->branchScopes()->where('status', 'active')->select('branch_id'));
        });
    }
}
