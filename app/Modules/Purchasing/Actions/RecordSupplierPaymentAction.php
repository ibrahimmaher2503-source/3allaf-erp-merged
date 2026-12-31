<?php

declare(strict_types=1);

namespace App\Modules\Purchasing\Actions;

use App\Models\User;
use App\Modules\CashControl\Actions\RecordCashTransactionAction;
use App\Modules\CashControl\Models\CashAccount;
use App\Modules\Catalog\Models\Supplier;
use App\Modules\Platform\Actions\RecordAuditEvent;
use App\Modules\Platform\Models\Company;
use App\Modules\Platform\Models\PaymentMethod;
use App\Modules\Platform\Models\Store;
use App\Modules\Platform\Support\PaymentMethodSemantics;
use App\Modules\Purchasing\Models\SupplierPayment;
use App\Modules\Retail\Models\CashMovement;
use App\Modules\Retail\Models\PosShift;
use App\Modules\Retail\Support\ActivePosDrawerResolver;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

final class RecordSupplierPaymentAction
{
    /**
     * Record a direct supplier payment on the supplier's running account (no invoice allocations).
     *
     * @param  array<int, array<string, mixed>>  $allocations  Ignored (kept only for backward-compatible positional calls).
     */
    public function execute(User $actor, Supplier $supplier, PaymentMethod $method, string $amount, array $allocations = [], string $idempotencyKey = '', ?string $paymentDate = null, string $currencyCode = 'EGP', ?int $cashAccountId = null, ?string $reference = null, ?string $evidenceReference = null, ?string $notes = null, ?PosShift $posShift = null, ?Company $company = null): SupplierPayment
    {
        Gate::forUser($actor)->authorize('purchase_invoices.approve');
        $amount = $this->money($amount);
        $currencyCode = $this->currency($currencyCode);
        $paymentDate = $this->date($paymentDate ?? now()->toDateString());
        $idempotencyKey = trim($idempotencyKey);
        if ($idempotencyKey === '') {
            throw new InvalidArgumentException(__('A supplier payment idempotency key is required.'));
        }

        $visibleCompanyIds = Store::query()->visibleTo($actor)->whereNotNull('company_id')->pluck('company_id')->unique()->values();
        if ($company === null) {
            if ($visibleCompanyIds->count() === 1) {
                $company = Company::query()->where('status', 'active')->find($visibleCompanyIds->first());
            }
            if ($company === null) {
                throw new InvalidArgumentException(__('Select a company for the supplier payment.'));
            }
        }
        $resolvedCompanyId = (int) $company->id;
        if (! $visibleCompanyIds->contains($resolvedCompanyId)) {
            throw new InvalidArgumentException(__('You are not authorized to record payments for this company.'));
        }

        $payload = [
            'supplier_id' => (int) $supplier->id,
            'company_id' => $resolvedCompanyId,
            'method_id' => (int) $method->id,
            'amount' => $amount,
            'allocations' => [],
            'payment_date' => $paymentDate,
            'currency_code' => $currencyCode,
            'cash_account_id' => $cashAccountId,
            'reference' => $reference,
            'evidence_reference' => $evidenceReference,
            'notes' => $notes,
        ];
        $payloadHash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        try {
            return DB::transaction(function () use ($actor, $supplier, $method, $amount, $idempotencyKey, $paymentDate, $currencyCode, $cashAccountId, $reference, $evidenceReference, $notes, $payloadHash, $posShift, $resolvedCompanyId): SupplierPayment {
                $existing = SupplierPayment::query()->where('idempotency_key', $idempotencyKey)->lockForUpdate()->first();
                if ($existing !== null) {
                    return $this->replay($existing, $payloadHash);
                }

                $company = Company::query()->whereKey($resolvedCompanyId)->where('status', 'active')->lockForUpdate()->firstOrFail();
                if (strtoupper((string) $company->currency_code) !== $currencyCode) {
                    throw new InvalidArgumentException(__('Supplier payment currency must match the selected company.'));
                }

                $supplier = Supplier::query()->with('supplierGroup:id,company_id')->lockForUpdate()->findOrFail($supplier->id);
                if ($supplier->status !== 'active') {
                    throw new InvalidArgumentException(__('Payments can only be recorded for an active supplier.'));
                }
                if ($supplier->supplierGroup !== null && (int) $supplier->supplierGroup->company_id !== $resolvedCompanyId) {
                    throw new InvalidArgumentException(__('The selected supplier does not belong to the selected company.'));
                }

                $method = PaymentMethod::query()->whereKey($method->id)->where('status', 'active')->firstOrFail();
                if ((bool) $method->requires_evidence && ! filled($evidenceReference)) {
                    throw new InvalidArgumentException(__('This payment method requires evidence reference.'));
                }

                $requiredElectronicType = PaymentMethodSemantics::requiredCashAccountType((string) $method->type);
                $cashAccount = null;
                $shift = null;
                $drawerCents = null;
                if ($requiredElectronicType !== null) {
                    if ($posShift !== null) {
                        throw new InvalidArgumentException(
                            str_starts_with(app()->getLocale(), 'ar')
                                ? 'لا يمكن صرف التحويل البنكي أو المحفظة الإلكترونية من درج الكاشير.'
                                : __('Bank transfer or e-wallet payments cannot use a POS cash drawer.')
                        );
                    }
                    if ($cashAccountId === null || $cashAccountId <= 0) {
                        throw new InvalidArgumentException(
                            $requiredElectronicType === 'bank'
                                ? (str_starts_with(app()->getLocale(), 'ar') ? 'اختر الحساب البنكي المحوَّل منه أولًا.' : __('Select the source bank account first.'))
                                : (str_starts_with(app()->getLocale(), 'ar') ? 'اختر المحفظة الإلكترونية المحوَّل منها أولًا.' : __('Select the source electronic wallet first.'))
                        );
                    }
                    $cashAccount = CashAccount::query()
                        ->where('company_id', $resolvedCompanyId)
                        ->whereRaw('UPPER(currency_code) = ?', [$currencyCode])
                        ->where('type', $requiredElectronicType)
                        ->where('status', 'active')
                        ->lockForUpdate()
                        ->find($cashAccountId);
                    if ($cashAccount === null) {
                        throw new InvalidArgumentException(
                            $requiredElectronicType === 'bank'
                                ? (str_starts_with(app()->getLocale(), 'ar') ? 'الحساب البنكي المختار غير نشط أو لا يطابق الشركة والعملة.' : __('The selected bank account is inactive or does not match this company and currency.'))
                                : (str_starts_with(app()->getLocale(), 'ar') ? 'المحفظة الإلكترونية المختارة غير نشطة أو لا تطابق الشركة والعملة.' : __('The selected electronic wallet is inactive or does not match this company and currency.'))
                        );
                    }
                } elseif (! $method->isCash()) {
                    if ($cashAccountId !== null || $posShift !== null) {
                        throw new InvalidArgumentException(__('Non-cash supplier payments cannot use a cash account or POS drawer.'));
                    }
                } else {
                    if ($cashAccountId !== null && $posShift !== null) {
                        throw new InvalidArgumentException(__('Choose either a treasury cash account or a POS drawer shift, not both.'));
                    }
                    if ($cashAccountId !== null) {
                        $cashAccount = CashAccount::query()
                            ->where('company_id', $resolvedCompanyId)
                            ->where('currency_code', $currencyCode)
                            ->where('type', 'cash')
                            ->where('status', 'active')
                            ->lockForUpdate()
                            ->findOrFail($cashAccountId);
                    } else {
                        $resolver = app(ActivePosDrawerResolver::class);
                        if ($posShift !== null) {
                            $shift = PosShift::query()->open()->with('store')->lockForUpdate()->findOrFail($posShift->id);
                            if (! $shift->status->acceptsActivity() || (int) $shift->store?->company_id !== $resolvedCompanyId || strtoupper((string) $shift->currency_code) !== $currencyCode) {
                                throw new InvalidArgumentException(__('Selected POS shift cannot pay cash for this company or currency.'));
                            }
                        } else {
                            $shift = $resolver->resolveForCashOperation($actor, $resolvedCompanyId, $currencyCode, lockForUpdate: true);
                        }
                        if ($shift !== null) {
                            $drawerCents = $resolver->drawerCentAmount($amount);
                        } else {
                            throw new InvalidArgumentException(__('No open daily cash drawer POS shift found. Open a POS shift first or select a treasury account explicitly from Advanced options.'));
                        }
                    }
                }

                $payment = SupplierPayment::query()->create([
                    'supplier_id' => $supplier->id,
                    'company_id' => $resolvedCompanyId,
                    'payment_method_id' => $method->id,
                    'cash_account_id' => $cashAccount?->id,
                    'shift_id' => $shift?->id,
                    'payment_date' => $paymentDate,
                    'currency_code' => $currencyCode,
                    'amount' => $amount,
                    'reference' => filled($reference) ? trim($reference) : null,
                    'evidence_reference' => filled($evidenceReference) ? trim($evidenceReference) : null,
                    'notes' => filled($notes) ? trim($notes) : null,
                    'status' => 'approved',
                    'idempotency_key' => $idempotencyKey,
                    'payload_hash' => $payloadHash,
                    'created_by' => $actor->id,
                    'approved_by' => $actor->id,
                    'approved_at' => now(),
                ]);

                if ($cashAccount !== null) {
                    $supplierLabel = $supplier->name_ar ?: $supplier->name_en ?: ('#'.$supplier->id);
                    $description = str_starts_with(app()->getLocale(), 'ar')
                        ? 'سداد مورد — '.$supplierLabel
                        : __('Supplier payment — :name', ['name' => $supplierLabel]);
                    app(RecordCashTransactionAction::class)->execute($actor, $cashAccount, bcsub('0', $amount, 4), 'supplier_payment', $description, 'supplier-payment:'.$payment->id.':cash', $paymentDate, SupplierPayment::class, $payment->id, $reference, ability: 'purchase_invoices.approve');
                } elseif ($shift !== null && $drawerCents !== null) {
                    CashMovement::query()->create([
                        'shift_id' => $shift->getKey(),
                        'cash_drawer_id' => $shift->cash_drawer_id,
                        'branch_id' => $shift->branch_id,
                        'store_id' => $shift->store_id,
                        'movement_type' => CashMovement::TYPE_SUPPLIER_PAYMENT,
                        'amount' => bcsub('0.00', $drawerCents, 2),
                        'reason' => __('Supplier payment: :name', ['name' => $supplier->name_ar ?: $supplier->name_en ?: ('#'.$supplier->id)]),
                        'reference' => 'supplier-payment:'.$payment->id,
                        'idempotency_key' => 'SUPPLIER-PAYMENT-DRAWER:'.$payment->id,
                        'created_by' => $actor->id,
                        'approved_by' => $actor->id,
                        'approved_at' => now(),
                    ]);
                }

                app(RecordAuditEvent::class)->execute(
                    'procurement',
                    'supplier_payment_recorded',
                    $payment,
                    null,
                    ['company_id' => $resolvedCompanyId, 'amount' => $amount, 'currency_code' => $currencyCode, 'cash_account_id' => $cashAccount?->id, 'shift_id' => $shift?->id, 'allocation_count' => 0],
                    metadata: ['supplier_id' => $supplier->id, 'company_id' => $resolvedCompanyId, 'idempotency_key' => $idempotencyKey, 'shift_id' => $shift?->id],
                );

                return $payment->fresh(['supplier', 'company', 'paymentMethod']);
            }, 5);
        } catch (UniqueConstraintViolationException $exception) {
            $existing = SupplierPayment::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing !== null) {
                return $this->replay($existing, $payloadHash);
            }
            throw $exception;
        }
    }

    private function replay(SupplierPayment $payment, string $payloadHash): SupplierPayment
    {
        if (! hash_equals((string) $payment->payload_hash, $payloadHash)) {
            throw new InvalidArgumentException(__('This supplier payment idempotency key was already used with different data.'));
        }

        return $payment->loadMissing(['supplier', 'company', 'paymentMethod']);
    }

    private function money(string $value): string
    {
        $value = trim($value);
        if (! preg_match('/^(?:0|[1-9]\d*)(?:\.\d{1,4})?$/', $value) || bccomp($value, '0', 4) <= 0) {
            throw new InvalidArgumentException(__('Supplier payment amount must be a positive decimal.'));
        }

        return bcadd($value, '0', 4);
    }

    private function currency(string $value): string
    {
        $value = strtoupper(trim($value));
        if (! preg_match('/^[A-Z]{3}$/', $value)) {
            throw new InvalidArgumentException(__('Currency code must contain three letters.'));
        }

        return $value;
    }

    private function date(string $value): string
    {
        $parts = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $matches) ? $matches : [];
        if ($parts === [] || ! checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1])) {
            throw new InvalidArgumentException(__('Supplier payment date is invalid.'));
        }

        return $value;
    }
}
