<?php

namespace App\Modules\Pricing\Actions;

use App\Models\User;
use App\Modules\Customer\Models\CustomerGroup;
use App\Modules\Platform\Actions\RecordAuditEvent;
use App\Modules\Pricing\Models\PriceList;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

final class AssignCustomerGroupPriceListAction
{
    public function execute(User $actor, CustomerGroup $group, ?PriceList $list): CustomerGroup
    {
        Gate::forUser($actor)->authorize('pricing_lists.assign');

        return DB::transaction(function () use ($actor, $group, $list): CustomerGroup {
            $locked = CustomerGroup::query()->lockForUpdate()->findOrFail($group->id);
            if ($list !== null && ((int) $list->company_id !== (int) $locked->company_id || ! $list->isEffective() || $list->isBase())) {
                throw new InvalidArgumentException(__('Select an active price list belonging to the customer company.'));
            }

            $before = ['price_list_id' => $locked->price_list_id];
            $locked->fill([
                'price_list_id' => $list?->id,
                'updated_by' => $actor->id,
                'lock_version' => ((int) $locked->lock_version) + 1,
            ])->save();

            app(RecordAuditEvent::class)->execute(
                category: 'pricing',
                event: 'assign_customer_group_price_list',
                source: $locked,
                before: $before,
                after: ['price_list_id' => $list?->id],
                reasonText: __('Customer group pricing level changed.'),
            );

            return $locked->fresh('priceList');
        });
    }
}
