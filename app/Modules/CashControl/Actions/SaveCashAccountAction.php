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
 * Create or edit a treasury account (cash box, bank or wallet).
 *
 * An optional opening balance is posted once, as an append-only `opening_balance` transaction.
 * After an account has movements its type, currency and company are fixed so its history stays valid.
 */
final class SaveCashAccountAction
{
    public const TYPES = ['cash', 'bank', 'wallet'];

    /**
     * @param  array{company_id?: int|string, code: string, name_ar: string, name_en?: ?string, type: string, currency_code: string, opening_balance?: ?string, opening_date?: ?string}  $data
     */
    public function execute(User $actor, array $data, ?int $id = null): CashAccount
    {
        Gate::forUser($actor)->authorize('shifts_cash_movements.approve');

        $code = strtoupper(trim((string) $data['code']));
        $nameAr = trim((string) $data['name_ar']);
        $nameEn = filled($data['name_en'] ?? null) ? trim((string) $data['name_en']) : null;
        $type = (string) $data['type'];
        $currency = strtoupper(trim((string) $data['currency_code']));
        $opening = filled($data['opening_balance'] ?? null) ? trim((string) $data['opening_balance']) : null;

        if ($code === '' || $nameAr === '') {
            throw new InvalidArgumentException(__('Account code and Arabic name are required.'));
        }
        if (! in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException(__('Unsupported treasury account type.'));
        }
        if (! preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new InvalidArgumentException(__('Currency must be a three-letter code.'));
        }

        return DB::transaction(function () use ($actor, $data, $id, $code, $nameAr, $nameEn, $type, $currency, $opening): CashAccount {
            $visibleCompanies = Store::query()->visibleTo($actor)->select('company_id');

            if ($id === null) {
                $companyId = (int) ($data['company_id'] ?? 0);
                abort_unless(DB::table('companies')->whereIn('id', $visibleCompanies)->where('id', $companyId)->exists(), 403);
                $this->assertUniqueCode($companyId, $code);

                $account = CashAccount::query()->create([
                    'company_id' => $companyId, 'code' => $code, 'name_ar' => $nameAr, 'name_en' => $nameEn,
                    'type' => $type, 'currency_code' => $currency, 'status' => 'active',
                ]);
                app(RecordAuditEvent::class)->execute('cash_control', 'cash_account_created', $account, after: $account->only(['company_id', 'code', 'name_ar', 'type', 'currency_code', 'status']), metadata: ['actor_id' => $actor->id]);

                if ($opening !== null && bccomp($opening, '0', 4) !== 0) {
                    app(RecordCashTransactionAction::class)->execute(
                        $actor, $account, $opening, 'opening_balance', __('Opening balance'),
                        'cash-account:'.$account->id.':opening-balance', filled($data['opening_date'] ?? null) ? (string) $data['opening_date'] : now()->toDateString(),
                    );
                }

                return $account->fresh();
            }

            $account = CashAccount::query()->whereIn('company_id', $visibleCompanies)->lockForUpdate()->findOrFail($id);
            $this->assertUniqueCode((int) $account->company_id, $code, (int) $account->id);
            $hasMovements = $account->transactions()->exists();
            if ($hasMovements && ($type !== $account->type || $currency !== $account->currency_code)) {
                throw new InvalidArgumentException(__('Type and currency cannot change after the account has movements.'));
            }
            if ($type !== 'cash' && DB::table('cash_drawers')->where('treasury_cash_account_id', $account->id)->exists()) {
                throw new InvalidArgumentException(__('This account is linked to a cashier drawer, so it must stay a cash account.'));
            }

            $before = $account->only(['code', 'name_ar', 'name_en', 'type', 'currency_code']);
            $account->update(['code' => $code, 'name_ar' => $nameAr, 'name_en' => $nameEn, 'type' => $type, 'currency_code' => $currency]);
            app(RecordAuditEvent::class)->execute('cash_control', 'cash_account_updated', $account, before: $before, after: $account->only(['code', 'name_ar', 'name_en', 'type', 'currency_code']), metadata: ['actor_id' => $actor->id]);

            return $account->fresh();
        });
    }

    private function assertUniqueCode(int $companyId, string $code, ?int $exceptId = null): void
    {
        $taken = CashAccount::query()->where('company_id', $companyId)->where('code', $code)
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))->exists();
        if ($taken) {
            throw new InvalidArgumentException(__('Another treasury account already uses this code.'));
        }
    }
}
