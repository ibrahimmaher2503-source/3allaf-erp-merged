<?php

declare(strict_types=1);

namespace App\Modules\CashControl\Actions;

use App\Models\User;
use App\Modules\CashControl\Models\CashAccount;
use App\Modules\CashControl\Models\CashTransaction;
use App\Modules\CashControl\Support\CashAccountBalance;
use App\Modules\Platform\Actions\RecordAuditEvent;
use App\Modules\Platform\Models\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * Move money between two treasury accounts of the same company and currency, e.g. cash box to bank.
 *
 * It posts a `transfer_out` on the source and a `transfer_in` on the destination in one transaction,
 * both carrying the same `TRF-` reference. The source may not go below zero. The form's idempotency
 * key makes a repeated submit return the first transfer instead of moving the money twice.
 */
final class TransferBetweenCashAccountsAction
{
    /** @return array{reference: string, out: CashTransaction, in: CashTransaction} */
    public function execute(User $actor, int $fromId, int $toId, string $amount, string $date, string $note, string $idempotencyKey): array
    {
        Gate::forUser($actor)->authorize('shifts_cash_movements.approve');

        $amount = trim($amount);
        if (! preg_match('/^(?:0|[1-9]\d*)(?:\.\d{1,4})?$/', $amount) || bccomp($amount, '0', 4) <= 0) {
            throw new InvalidArgumentException(__('Transfer amount must be greater than zero.'));
        }
        if ($fromId === $toId) {
            throw new InvalidArgumentException(__('Choose two different accounts.'));
        }
        $idempotencyKey = trim($idempotencyKey);
        if ($idempotencyKey === '') {
            throw new InvalidArgumentException(__('The transfer form expired. Please reload and try again.'));
        }
        $reference = 'TRF-'.strtoupper(substr(hash('sha256', $idempotencyKey), 0, 10));
        $note = trim($note);

        return DB::transaction(function () use ($actor, $fromId, $toId, $amount, $date, $note, $idempotencyKey, $reference): array {
            $visibleCompanies = Store::query()->visibleTo($actor)->select('company_id');
            // Lock both accounts in id order so two opposite transfers cannot deadlock.
            $accounts = CashAccount::query()->whereIn('company_id', $visibleCompanies)->whereKey([$fromId, $toId])
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $from = $accounts->get($fromId) ?? abort(404);
            $to = $accounts->get($toId) ?? abort(404);

            if ((int) $from->company_id !== (int) $to->company_id) {
                throw new InvalidArgumentException(__('Both accounts must belong to the same company.'));
            }
            if ($from->currency_code !== $to->currency_code) {
                throw new InvalidArgumentException(__('Both accounts must use the same currency.'));
            }
            if ($from->status !== 'active' || $to->status !== 'active') {
                throw new InvalidArgumentException(__('Both accounts must be active.'));
            }

            $name = fn (CashAccount $account): string => str_starts_with(app()->getLocale(), 'ar') ? $account->name_ar : ($account->name_en ?: $account->name_ar);
            $description = $note !== ''
                ? $note
                : __('Transfer from :from to :to', ['from' => $name($from), 'to' => $name($to)]);
            $outKey = 'cash-transfer:'.$idempotencyKey.':out';
            $alreadyPosted = DB::table('cash_transactions')->where('idempotency_key', $outKey)->exists();
            if (! $alreadyPosted) {
                $balance = app(CashAccountBalance::class)->for($from);
                if (bccomp($balance, $amount, 4) < 0) {
                    throw new InvalidArgumentException(__('Insufficient balance in :account. Available: :balance', ['account' => $name($from), 'balance' => number_format((float) $balance, 2)]));
                }
            }

            $recorder = app(RecordCashTransactionAction::class);
            $out = $recorder->execute($actor, $from, bcsub('0', $amount, 4), 'transfer_out', $description, $outKey, $date, reference: $reference);
            $in = $recorder->execute($actor, $to, $amount, 'transfer_in', $description, 'cash-transfer:'.$idempotencyKey.':in', $date, reference: $reference);

            if (! $alreadyPosted) {
                app(RecordAuditEvent::class)->execute('cash_control', 'cash_account_transfer', $from,
                    after: ['reference' => $reference, 'from_account_id' => $from->id, 'to_account_id' => $to->id, 'amount' => $amount, 'date' => $date],
                    reasonText: $description, metadata: ['actor_id' => $actor->id, 'out_transaction_id' => $out->id, 'in_transaction_id' => $in->id]);
            }

            return ['reference' => $reference, 'out' => $out, 'in' => $in];
        });
    }
}
