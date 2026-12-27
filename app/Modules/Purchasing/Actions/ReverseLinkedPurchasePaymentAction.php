<?php

declare(strict_types=1);

namespace App\Modules\Purchasing\Actions;

use App\Models\User;
use App\Modules\CashControl\Actions\RecordCashTransactionAction;
use App\Modules\CashControl\Models\CashAccount;
use App\Modules\CashControl\Models\CashTransaction;
use App\Modules\Platform\Actions\RecordAuditEvent;
use App\Modules\Purchasing\Models\PurchaseInvoice;
use App\Modules\Purchasing\Models\SupplierPayment;
use App\Modules\Retail\Enums\ShiftState;
use App\Modules\Retail\Models\CashMovement;
use App\Modules\Retail\Models\PosShift;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class ReverseLinkedPurchasePaymentAction
{
    /**
     * Reverse the latest active supplier payment linked to a purchase invoice (if any),
     * together with its treasury CashTransaction reversal or open POS drawer counter-movement.
     */
    public function execute(User $actor, PurchaseInvoice $invoice, string $reason, string $ability = 'purchase_invoices.reverse'): ?SupplierPayment
    {
        $run = function () use ($actor, $invoice, $reason, $ability): ?SupplierPayment {
            $payment = SupplierPayment::findActiveForPurchaseInvoice($invoice->id, lockForUpdate: true);
            if ($payment === null) {
                return null;
            }

            if ($payment->shift_id !== null) {
                $shift = PosShift::query()->lockForUpdate()->find($payment->shift_id);
                $originalMovement = CashMovement::query()
                    ->where('idempotency_key', 'SUPPLIER-PAYMENT-DRAWER:'.$payment->id)
                    ->lockForUpdate()
                    ->first();

                if ($originalMovement !== null) {
                    if ($shift === null || $shift->status !== ShiftState::Open) {
                        throw new InvalidArgumentException(
                            str_starts_with(app()->getLocale(), 'ar')
                                ? "لا يمكن عكس الدفعة النقدية المرتبطة بالفاتورة لأن وردية درج الكاشير (#{$payment->shift_id}) أُغلقت بالفعل."
                                : __('Cannot reverse the cash payment linked to this invoice because POS shift #:id is already closed.', ['id' => $payment->shift_id]),
                        );
                    }

                    $reversalKey = 'SUPPLIER-PAYMENT-DRAWER-REVERSAL:'.$payment->id;
                    if (! CashMovement::query()->where('idempotency_key', $reversalKey)->exists()) {
                        $counterAmount = ltrim(bcadd((string) $originalMovement->amount, '0', 2), '-');
                        $invLabel = $invoice->invoice_number ?: ('#'.$invoice->id);
                        CashMovement::query()->create([
                            'shift_id' => $shift->getKey(),
                            'cash_drawer_id' => $shift->cash_drawer_id,
                            'branch_id' => $shift->branch_id,
                            'store_id' => $shift->store_id,
                            'movement_type' => CashMovement::TYPE_SUPPLIER_PAYMENT,
                            'amount' => $counterAmount,
                            'reason' => str_starts_with(app()->getLocale(), 'ar')
                                ? "عكس سداد مورد مرتبط بفاتورة الشراء {$invLabel}: {$reason}"
                                : __('Reversal of supplier payment linked to purchase invoice :number: :reason', ['number' => $invLabel, 'reason' => $reason]),
                            'reference' => 'supplier-payment-reversal:'.$payment->id,
                            'idempotency_key' => $reversalKey,
                            'created_by' => $actor->id,
                            'approved_by' => $actor->id,
                            'approved_at' => now(),
                        ]);
                    }
                }
            } elseif ($payment->cash_account_id !== null) {
                $originalTx = CashTransaction::query()
                    ->where('idempotency_key', 'supplier-payment:'.$payment->id.':cash')
                    ->lockForUpdate()
                    ->first();

                if ($originalTx !== null && ! $originalTx->reversal()->exists()) {
                    $cashAccount = CashAccount::query()->findOrFail($payment->cash_account_id);
                    app(RecordCashTransactionAction::class)->execute(
                        $actor,
                        $cashAccount,
                        bcsub('0', (string) $originalTx->amount, 4),
                        'reversal',
                        __('Reversal of supplier payment for purchase invoice :number', ['number' => $invoice->invoice_number ?: ('#'.$invoice->id)]),
                        'supplier-payment:'.$payment->id.':cash:reversal',
                        now()->toDateString(),
                        SupplierPayment::class,
                        $payment->id,
                        $invoice->invoice_number,
                        reversalOf: $originalTx,
                        ability: $ability,
                    );
                }
            }

            $payment->markReversed();

            app(RecordAuditEvent::class)->execute(
                category: 'procurement',
                event: 'reverse_supplier_payment',
                source: $payment,
                before: ['status' => 'approved'],
                after: ['status' => 'reversed'],
                storeId: $invoice->store_id,
                reasonText: $reason,
                metadata: [
                    'purchase_invoice_id' => $invoice->id,
                    'amount' => (string) $payment->amount,
                    'shift_id' => $payment->shift_id,
                    'cash_account_id' => $payment->cash_account_id,
                ],
            );

            return $payment;
        };

        return DB::transactionLevel() > 0 ? $run() : DB::transaction($run, 5);
    }
}
