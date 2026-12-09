<?php

declare(strict_types=1);

namespace App\Modules\Purchasing\Actions;

use App\Models\User;
use App\Modules\CashControl\Actions\RecordCashTransactionAction;
use App\Modules\CashControl\Models\CashAccount;
use App\Modules\Catalog\Models\Supplier;
use App\Modules\Platform\Models\Company;
use App\Modules\Platform\Models\PaymentMethod;
use App\Modules\Purchasing\Models\PurchaseInvoice;
use App\Modules\Purchasing\Support\SupplierBalance;
use App\Modules\Retail\Models\CashMovement;
use App\Modules\Retail\Models\PosShift;
use App\Modules\Retail\Support\ActivePosDrawerResolver;
use App\Support\OldestOutstandingAllocator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * Owner-approved Core extension (2026-11-30): paying a supplier more than the selected invoices
 * settles old balances automatically instead of being rejected.
 *
 * Order: the selected invoices (each capped at its outstanding), then the supplier's other open
 * invoices oldest first, then a credit adjustment for whatever is left. That adjustment first
 * reduces manual (opening) supplier debt and, if nothing is owed, leaves an advance with the
 * supplier (a negative balance used by later invoices). Cash leaves the cash account for the full
 * amount. Everything runs in one transaction and replays safely with the same idempotency key.
 * An exact payment goes through RecordSupplierPaymentAction unchanged.
 */
final class RecordSupplierPaymentWithExcessAction
{
    /**
     * @param  array<int, string>  $requested  invoice id => amount the user typed for it
     * @return array{allocations: list<array{purchase_invoice_id:int, amount:string}>, leftover: string}
     */
    public function plan(User $actor, Supplier $supplier, Company $company, string $currencyCode, string $amount, array $requested): array
    {
        $open = app(SupplierBalance::class)->outstandingInvoices($supplier, $actor, $company, $currencyCode)
            ->mapWithKeys(fn (PurchaseInvoice $invoice): array => [(int) $invoice->id => (string) $invoice->current_outstanding])->all();

        return $this->split($open, $amount, $requested);
    }

    /**
     * Pure split, oldest first. $openOutstanding must be ordered oldest first (invoice id => outstanding).
     *
     * @param  array<int, string>  $openOutstanding
     * @param  array<int, string>  $requested
     * @return array{allocations: list<array{purchase_invoice_id:int, amount:string}>, leftover: string}
     */
    public function split(array $openOutstanding, string $amount, array $requested): array
    {
        $remainingByInvoice = collect($openOutstanding)->map(fn (string $outstanding): string => bcadd($outstanding, '0', 4));
        $left = bcadd($amount, '0', 4);
        $allocated = [];

        foreach ($requested as $invoiceId => $value) {
            $capacity = $remainingByInvoice->get((int) $invoiceId, '0.0000');
            $take = $this->min($this->min(bcadd((string) $value, '0', 4), $capacity), $left);
            if (bccomp($take, '0', 4) > 0) {
                $allocated[(int) $invoiceId] = $take;
                $remainingByInvoice->put((int) $invoiceId, bcsub($capacity, $take, 4));
                $left = bcsub($left, $take, 4);
            }
        }
        if (bccomp($left, '0', 4) > 0) {
            $documents = $remainingByInvoice->map(fn (string $outstanding, int $id): array => ['id' => $id, 'outstanding' => $outstanding])->values();
            foreach (app(OldestOutstandingAllocator::class)->allocate($documents, $left) as $invoiceId => $take) {
                $allocated[(int) $invoiceId] = bcadd($allocated[(int) $invoiceId] ?? '0', $take, 4);
                $left = bcsub($left, $take, 4);
            }
        }

        return [
            'allocations' => collect($allocated)->map(fn (string $value, int $id): array => ['purchase_invoice_id' => $id, 'amount' => $value])->values()->all(),
            'leftover' => $left,
        ];
    }

    /** @param array<int, string> $requested */
    public function execute(User $actor, Supplier $supplier, Company $company, PaymentMethod $method, string $amount, array $requested, string $idempotencyKey, ?string $paymentDate = null, string $currencyCode = 'EGP', ?int $cashAccountId = null, ?string $reference = null, ?string $evidenceReference = null, ?string $notes = null, ?PosShift $posShift = null): array
    {
        Gate::forUser($actor)->authorize('purchase_invoices.approve');
        $amount = bcadd($amount, '0', 4);
        if (bccomp($amount, '0', 4) <= 0) {
            throw new InvalidArgumentException(__('Supplier payment amount must be greater than zero.'));
        }
        $currencyCode = strtoupper(trim($currencyCode));
        $paymentDate ??= now()->toDateString();

        return DB::transaction(function () use ($actor, $supplier, $company, $method, $amount, $requested, $idempotencyKey, $paymentDate, $currencyCode, $cashAccountId, $reference, $evidenceReference, $notes, $posShift): array {
            $supplier = Supplier::query()->lockForUpdate()->findOrFail($supplier->id);
            $plan = $this->plan($actor, $supplier, $company, $currencyCode, $amount, $requested);
            $payment = null;
            if ($plan['allocations'] !== []) {
                $allocatedTotal = array_reduce($plan['allocations'], fn (string $sum, array $row): string => bcadd($sum, $row['amount'], 4), '0.0000');
                $payment = app(RecordSupplierPaymentAction::class)->execute($actor, $supplier, $method, $allocatedTotal, $plan['allocations'], $idempotencyKey, $paymentDate, $currencyCode, $cashAccountId, $reference, $evidenceReference, $notes, $posShift);
            }

            $adjustment = null;
            if (bccomp($plan['leftover'], '0', 4) > 0) {
                $method = PaymentMethod::query()->whereKey($method->id)->where('status', 'active')->firstOrFail();
                if (! $method->isCash() && ($cashAccountId !== null || $posShift !== null)) {
                    throw new InvalidArgumentException(__('Non-cash supplier payments cannot use a cash account or POS drawer.'));
                }
                if ($cashAccountId !== null && $posShift !== null) {
                    throw new InvalidArgumentException(__('Choose either a treasury cash account or a POS drawer shift, not both.'));
                }
                $cashAccount = null;
                $shift = $payment?->shift;
                $leftoverCents = null;
                $resolver = app(ActivePosDrawerResolver::class);
                if ($cashAccountId !== null) {
                    $cashAccount = CashAccount::query()->where('company_id', $company->id)->where('currency_code', $currencyCode)->where('type', 'cash')->where('status', 'active')->lockForUpdate()->findOrFail($cashAccountId);
                } elseif ($method->isCash()) {
                    if ($shift === null) {
                        $shift = $posShift !== null
                            ? PosShift::query()->open()->with('store')->lockForUpdate()->findOrFail($posShift->id)
                            : $resolver->resolveForCashOperation($actor, (int) $company->id, $currencyCode, lockForUpdate: true);
                    } else {
                        $shift = PosShift::query()->open()->with('store')->lockForUpdate()->findOrFail($shift->id);
                    }
                    if ($shift !== null) {
                        if (! $shift->status->acceptsActivity() || (int) $shift->store?->company_id !== (int) $company->id || strtoupper((string) $shift->currency_code) !== $currencyCode) {
                            throw new InvalidArgumentException(__('Selected POS shift cannot pay cash for this company or currency.'));
                        }
                        $leftoverCents = $resolver->drawerCentAmount($plan['leftover']);
                    } else {
                        $fallback = $resolver->fallbackSingleCashAccount((int) $company->id, $currencyCode);
                        if ($fallback === null) {
                            throw new InvalidArgumentException(__('Open a POS shift or select a cash account for cash supplier payments.'));
                        }
                        $cashAccount = CashAccount::query()->lockForUpdate()->findOrFail($fallback->id);
                    }
                }
                $owedBefore = app(SupplierBalance::class)->for($supplier, $currencyCode);
                $reason = bccomp($owedBefore, $plan['leftover'], 4) >= 0
                    ? __('Supplier payment excess applied to old supplier debt')
                    : __('Supplier payment excess kept as an advance with the supplier');
                $adjustment = app(PostSupplierAccountAdjustmentAction::class)->execute($actor, $supplier, 'credit', $plan['leftover'], $reason, 'SUPPLIER-PAY-EXCESS:'.$idempotencyKey, adjustmentDate: $paymentDate, currencyCode: $currencyCode, reference: $reference);
                if ($cashAccount !== null) {
                    app(RecordCashTransactionAction::class)->execute($actor, $cashAccount, bcsub('0', $plan['leftover'], 4), 'supplier_payment', $reason, 'supplier-payment-excess:'.$idempotencyKey.':cash', $paymentDate, $adjustment::class, (int) $adjustment->id, $reference);
                } elseif ($shift !== null && $leftoverCents !== null) {
                    CashMovement::query()->firstOrCreate(
                        ['idempotency_key' => 'SUPPLIER-PAY-EXCESS-DRAWER:'.$idempotencyKey],
                        [
                            'shift_id' => $shift->getKey(),
                            'cash_drawer_id' => $shift->cash_drawer_id,
                            'branch_id' => $shift->branch_id,
                            'store_id' => $shift->store_id,
                            'movement_type' => CashMovement::TYPE_SUPPLIER_PAYMENT,
                            'amount' => bcsub('0.00', $leftoverCents, 2),
                            'reason' => $reason.' · '.($supplier->name_ar ?: $supplier->name_en ?: ('#'.$supplier->id)),
                            'reference' => 'supplier-adjustment:'.$adjustment->id,
                            'created_by' => $actor->id,
                            'approved_by' => $actor->id,
                            'approved_at' => now(),
                        ],
                    );
                }
            }

            return ['payment' => $payment, 'adjustment' => $adjustment, 'allocations' => $plan['allocations'], 'leftover' => $plan['leftover']];
        }, 5);
    }

    private function min(string $a, string $b): string
    {
        return bccomp($a, $b, 4) <= 0 ? $a : $b;
    }
}
