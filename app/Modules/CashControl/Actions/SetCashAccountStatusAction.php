<?php

declare(strict_types=1);

namespace App\Modules\CashControl\Actions;

use App\Models\User;
use App\Modules\CashControl\Models\CashAccount;
use App\Modules\Platform\Actions\RecordAuditEvent;
use App\Modules\Platform\Models\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * Activate or deactivate a treasury account. An inactive account keeps its history and balance
 * but accepts no new movements and disappears from payment and drawer pickers.
 */
final class SetCashAccountStatusAction
{
    public function execute(User $actor, int $id, bool $active): CashAccount
    {
        Gate::forUser($actor)->authorize('shifts_cash_movements.approve');

        return DB::transaction(function () use ($actor, $id, $active): CashAccount {
            $account = CashAccount::query()
                ->whereIn('company_id', Store::query()->visibleTo($actor)->select('company_id'))
                ->lockForUpdate()
                ->findOrFail($id);
            $status = $active ? 'active' : 'inactive';
            if ($account->status === $status) {
                return $account;
            }
            if (! $active && DB::table('cash_drawers')->where('treasury_cash_account_id', $account->id)->where('status', 'active')->exists()) {
                throw new InvalidArgumentException(__('An active cashier drawer transfers its cash to this account. Link the drawer to another account first.'));
            }

            $before = $account->only(['status']);
            $account->update(['status' => $status]);
            app(RecordAuditEvent::class)->execute('cash_control', $active ? 'cash_account_activated' : 'cash_account_deactivated', $account, before: $before, after: $account->only(['status']), metadata: ['actor_id' => $actor->id]);

            return $account->fresh();
        });
    }
}
