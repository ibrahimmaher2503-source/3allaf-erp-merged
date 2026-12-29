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
 * Delete a treasury account that was never used. Any account with a movement or a reference from
 * a drawer, expense, customer receipt or supplier payment must be deactivated instead, so the
 * financial history is never lost.
 */
final class DeleteCashAccountAction
{
    /** Tables holding a `cash_account_id` or drawer link that would lose history on delete. */
    private const REFERENCES = [
        ['cash_transactions', 'cash_account_id'],
        ['cash_drawers', 'treasury_cash_account_id'],
        ['expenses', 'cash_account_id'],
        ['customer_receipts', 'cash_account_id'],
        ['supplier_payments', 'cash_account_id'],
        ['sale_payments', 'cash_account_id'],
    ];

    public function execute(User $actor, int $id): void
    {
        Gate::forUser($actor)->authorize('shifts_cash_movements.approve');

        DB::transaction(function () use ($actor, $id): void {
            $account = CashAccount::query()
                ->whereIn('company_id', Store::query()->visibleTo($actor)->select('company_id'))
                ->lockForUpdate()
                ->findOrFail($id);
            if (self::isUsed($account)) {
                throw new InvalidArgumentException(__('This account has movements or is linked to other records. Deactivate it instead of deleting.'));
            }

            app(RecordAuditEvent::class)->execute('cash_control', 'cash_account_deleted', $account, before: $account->only(['company_id', 'code', 'name_ar', 'name_en', 'type', 'currency_code', 'status']), metadata: ['actor_id' => $actor->id]);
            $account->delete();
        });
    }

    public static function isUsed(CashAccount $account): bool
    {
        return self::usedAmong([(int) $account->id]) !== [];
    }

    /**
     * @param  array<int, int>  $ids
     * @return array<int, int> the ids that have movements or references
     */
    public static function usedAmong(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $used = [];
        foreach (self::REFERENCES as [$table, $column]) {
            $used = [...$used, ...DB::table($table)->whereIn($column, $ids)->distinct()->pluck($column)->map(fn ($id): int => (int) $id)->all()];
        }

        return array_values(array_unique($used));
    }
}
