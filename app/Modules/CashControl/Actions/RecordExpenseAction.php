<?php

declare(strict_types=1);

namespace App\Modules\CashControl\Actions;

use App\Models\User;
use App\Modules\CashControl\Models\CashAccount;
use App\Modules\CashControl\Models\Expense;
use App\Modules\CashControl\Models\ExpenseCategory;
use App\Modules\Platform\Actions\RecordAuditEvent;
use App\Modules\Platform\Models\Company;
use App\Modules\Platform\Models\PaymentMethod;
use App\Modules\Platform\Models\Store;
use App\Modules\Platform\Support\PaymentMethodSemantics;
use App\Modules\Retail\Models\CashMovement;
use App\Modules\Retail\Models\PosShift;
use App\Modules\Retail\Support\ActivePosDrawerResolver;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

final class RecordExpenseAction
{
    public function execute(User $actor, Company $company, ExpenseCategory $category, string $amount, string $description, string $idempotencyKey, ?string $date = null, ?PaymentMethod $paymentMethod = null, ?CashAccount $cashAccount = null, ?string $reference = null, ?PosShift $posShift = null): Expense
    {
        Gate::forUser($actor)->authorize('shifts_cash_movements.approve');
        $amount = $this->money($amount);
        $description = trim($description);
        $idempotencyKey = trim($idempotencyKey);
        $date = $this->date($date ?? now()->toDateString());
        if ($description === '' || $idempotencyKey === '') {
            throw new InvalidArgumentException(__('Expense description and idempotency key are required.'));
        }

        $payload = ['company_id' => (int) $company->id, 'category_id' => (int) $category->id, 'amount' => $amount, 'description' => $description, 'date' => $date, 'payment_method_id' => $paymentMethod?->id, 'cash_account_id' => $cashAccount?->id, 'reference' => trim((string) $reference)];
        $payloadHash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        try {
            return DB::transaction(function () use ($actor, $company, $category, $amount, $description, $idempotencyKey, $date, $paymentMethod, $cashAccount, $reference, $payloadHash, $posShift): Expense {
                $company = Company::query()
                    ->whereIn('id', Store::query()->visibleTo($actor)->select('company_id'))
                    ->where('status', 'active')
                    ->lockForUpdate()
                    ->findOrFail($company->id);
                $existing = Expense::query()->where('idempotency_key', $idempotencyKey)->lockForUpdate()->first();
                if ($existing !== null) {
                    return $this->replay($existing, $payloadHash);
                }
                $category = ExpenseCategory::query()->where('company_id', $company->id)->where('active', true)->lockForUpdate()->findOrFail($category->id);
                $cashAccount = $cashAccount === null ? null : CashAccount::query()->where('company_id', $company->id)->where('status', 'active')->lockForUpdate()->findOrFail($cashAccount->id);
                $paymentMethod = $paymentMethod === null ? null : PaymentMethod::query()->where('status', 'active')->findOrFail($paymentMethod->id);
                $requiredElectronicType = $paymentMethod === null ? null : PaymentMethodSemantics::requiredCashAccountType((string) $paymentMethod->type);
                $currency = strtoupper((string) $company->currency_code);
                if ($requiredElectronicType !== null) {
                    if ($posShift !== null) {
                        throw new InvalidArgumentException(
                            str_starts_with(app()->getLocale(), 'ar')
                                ? 'لا يمكن صرف التحويل البنكي أو المحفظة الإلكترونية من درج الكاشير.'
                                : __('Bank transfer or e-wallet expenses cannot use a POS cash drawer.')
                        );
                    }
                    if ($cashAccount === null) {
                        throw new InvalidArgumentException(
                            $requiredElectronicType === 'bank'
                                ? (str_starts_with(app()->getLocale(), 'ar') ? 'اختر الحساب البنكي المحوَّل منه أولًا.' : __('Select the source bank account first.'))
                                : (str_starts_with(app()->getLocale(), 'ar') ? 'اختر المحفظة الإلكترونية المحوَّل منها أولًا.' : __('Select the source electronic wallet first.'))
                        );
                    }
                    if ($cashAccount->type !== $requiredElectronicType || strtoupper((string) $cashAccount->currency_code) !== $currency) {
                        throw new InvalidArgumentException(
                            $requiredElectronicType === 'bank'
                                ? (str_starts_with(app()->getLocale(), 'ar') ? 'الحساب البنكي المختار غير نشط أو لا يطابق الشركة والعملة.' : __('The selected bank account is inactive or does not match this company and currency.'))
                                : (str_starts_with(app()->getLocale(), 'ar') ? 'المحفظة الإلكترونية المختارة غير نشطة أو لا تطابق الشركة والعملة.' : __('The selected electronic wallet is inactive or does not match this company and currency.'))
                        );
                    }
                } elseif (! $paymentMethod?->isCash()) {
                    if ($cashAccount !== null || $posShift !== null) {
                        throw new InvalidArgumentException(__('Non-cash expenses cannot use a cash account or POS drawer.'));
                    }
                } else {
                    if ($cashAccount !== null && $posShift !== null) {
                        throw new InvalidArgumentException(__('Choose either a treasury cash account or a POS drawer shift, not both.'));
                    }
                    if ($cashAccount !== null && (strtoupper((string) $cashAccount->currency_code) !== $currency || $cashAccount->type !== 'cash')) {
                        throw new InvalidArgumentException(__('Cash expense account must match the company currency and be a cash account.'));
                    }
                }
                $shift = null;
                $drawerCents = null;
                if ($paymentMethod?->isCash() && $cashAccount === null) {
                    $resolver = app(ActivePosDrawerResolver::class);
                    if ($posShift !== null) {
                        $shift = PosShift::query()->open()->with('store')->lockForUpdate()->findOrFail($posShift->id);
                        if (! $shift->status->acceptsActivity() || (int) $shift->store?->company_id !== (int) $company->id || strtoupper((string) $shift->currency_code) !== $currency) {
                            throw new InvalidArgumentException(__('Selected POS shift cannot pay expenses for this company or currency.'));
                        }
                    } else {
                        $shift = $resolver->resolveForCashOperation($actor, (int) $company->id, $currency, lockForUpdate: true);
                    }
                    if ($shift !== null) {
                        $drawerCents = $resolver->drawerCentAmount($amount);
                    } else {
                        throw new InvalidArgumentException(__('No open daily cash drawer POS shift found. Open a POS shift first or select a treasury account explicitly from Advanced options.'));
                    }
                }

                $expense = Expense::query()->create([
                    'company_id' => $company->id, 'expense_category_id' => $category->id, 'cash_account_id' => $cashAccount?->id, 'shift_id' => $shift?->id,
                    'payment_method_id' => $paymentMethod?->id, 'expense_date' => $date, 'amount' => $amount,
                    'description' => $description, 'reference' => filled($reference) ? trim((string) $reference) : null,
                    'status' => 'approved', 'idempotency_key' => $idempotencyKey, 'payload_hash' => $payloadHash,
                    'created_by' => $actor->id, 'approved_by' => $actor->id, 'approved_at' => now(),
                ]);
                if ($cashAccount !== null) {
                    app(RecordCashTransactionAction::class)->execute($actor, $cashAccount, bcsub('0', $amount, 4), 'expense', $description, 'expense:'.$expense->id.':cash', $date, Expense::class, $expense->id, $reference);
                } elseif ($shift !== null && $drawerCents !== null) {
                    CashMovement::query()->create([
                        'shift_id' => $shift->getKey(),
                        'cash_drawer_id' => $shift->cash_drawer_id,
                        'branch_id' => $shift->branch_id,
                        'store_id' => $shift->store_id,
                        'movement_type' => CashMovement::TYPE_EXPENSE,
                        'amount' => bcsub('0.00', $drawerCents, 2),
                        'reason' => $description,
                        'reference' => 'expense:'.$expense->id,
                        'idempotency_key' => 'EXPENSE-DRAWER:'.$expense->id,
                        'created_by' => $actor->id,
                        'approved_by' => $actor->id,
                        'approved_at' => now(),
                    ]);
                }
                app(RecordAuditEvent::class)->execute('cash_control', 'expense_recorded', $expense, after: $expense->only(['company_id', 'expense_category_id', 'cash_account_id', 'shift_id', 'amount', 'expense_date']), reasonText: $description, metadata: ['actor_id' => $actor->id, 'idempotency_key' => $idempotencyKey, 'shift_id' => $shift?->id]);

                return $expense->load(['category', 'cashAccount', 'paymentMethod']);
            }, 5);
        } catch (UniqueConstraintViolationException $exception) {
            $existing = Expense::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing !== null) {
                return $this->replay($existing, $payloadHash);
            }
            throw $exception;
        }
    }

    private function replay(Expense $expense, string $payloadHash): Expense
    {
        if (! hash_equals((string) $expense->payload_hash, $payloadHash)) {
            throw new InvalidArgumentException(__('This expense idempotency key was already used with different data.'));
        }

        return $expense->loadMissing(['category', 'cashAccount', 'paymentMethod']);
    }

    /** @return numeric-string */
    private function money(string $value): string
    {
        $value = trim($value);
        if (! preg_match('/^(?:0|[1-9]\d*)(?:\.\d{1,4})?$/', $value) || bccomp($value, '0', 4) <= 0) {
            throw new InvalidArgumentException(__('Expense amount must be a positive decimal.'));
        }

        return bcadd($value, '0', 4);
    }

    private function date(string $value): string
    {
        $valid = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts) && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
        if (! $valid) {
            throw new InvalidArgumentException(__('Expense date is invalid.'));
        }

        return $value;
    }
}
