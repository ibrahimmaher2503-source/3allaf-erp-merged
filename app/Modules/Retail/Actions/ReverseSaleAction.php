<?php

declare(strict_types=1);

namespace App\Modules\Retail\Actions;

use App\Models\User;
use App\Modules\CashControl\Actions\RecordCashTransactionAction;
use App\Modules\CashControl\Models\CashTransaction;
use App\Modules\Customer\Models\CustomerReceipt;
use App\Modules\Inventory\Actions\PostInventoryMovement;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Platform\Actions\ExecuteCorrection;
use App\Modules\Platform\Actions\RecordAuditEvent;
use App\Modules\Platform\Data\CorrectionReferenceData;
use App\Modules\Platform\Enums\CorrectionType;
use App\Modules\Retail\Enums\ShiftState;
use App\Modules\Retail\Models\CashMovement;
use App\Modules\Retail\Models\PosShift;
use App\Modules\Retail\Models\Sale;
use App\Modules\Retail\Models\SalePayment;
use App\Modules\Retail\Support\SaleCorrectionGuard;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class ReverseSaleAction
{
    public function execute(User $actor, int $saleId, string $reason, ?int $expectedVersion = null): Sale
    {
        SaleCorrectionGuard::authorize($actor);

        $reason = trim($reason);
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException(
                str_starts_with(app()->getLocale(), 'ar')
                    ? 'يرجى إدخال سبب إلغاء واضح لا يقل عن 3 أحرف.'
                    : __('A reversal reason of at least 3 characters is required.'),
            );
        }

        return DB::transaction(function () use ($actor, $saleId, $reason, $expectedVersion): Sale {
            $sale = Sale::query()
                ->visibleTo($actor)
                ->with(['lines', 'payments'])
                ->lockForUpdate()
                ->findOrFail($saleId);

            if ($expectedVersion !== null && (int) $sale->lock_version !== $expectedVersion) {
                throw new InvalidArgumentException(__('This sale was modified in another session. Refresh and try again.'));
            }

            if ($sale->status === 'reversed') {
                return $sale->fresh(['lines', 'payments', 'customer', 'shift']);
            }

            if ($sale->status !== 'approved') {
                throw new InvalidArgumentException(__('Only approved sales can be reversed.'));
            }

            if (($blocker = SaleCorrectionGuard::linkedActivityBlocker($sale)) !== null) {
                throw new InvalidArgumentException($blocker);
            }

            $shift = $sale->shift_id !== null
                ? PosShift::query()->lockForUpdate()->find($sale->shift_id)
                : null;

            if (($closedBlocker = SaleCorrectionGuard::closedShiftPaidBlocker($sale, $shift)) !== null) {
                throw new InvalidArgumentException($closedBlocker);
            }

            // Reverse any POS change-kept-as-debt-payment receipt and its shift cash-in movement
            // so the customer's prior debt, older invoice balances, and drawer cash all restore cleanly.
            $changeDebtReceipt = CustomerReceipt::query()
                ->where('idempotency_key', 'POS-CHANGE-DEBT:'.$sale->id)
                ->where('status', 'approved')
                ->lockForUpdate()
                ->first();
            $changeDebtCashIn = CashMovement::query()
                ->where('idempotency_key', 'POS-CHANGE-DEBT-CASH:'.$sale->id)
                ->lockForUpdate()
                ->first();
            $changeDebtCashReversalId = null;

            if ($changeDebtReceipt !== null) {
                if ($changeDebtCashIn !== null && ($shift === null || $shift->status !== ShiftState::Open)) {
                    throw new InvalidArgumentException(
                        str_starts_with(app()->getLocale(), 'ar')
                            ? 'لا يمكن عكس سداد المديونية المرتبط بباقي الفاتورة بعد إغلاق الوردية.'
                            : __('Cannot reverse the shift cash movement for change kept as debt payment after the shift is closed.'),
                    );
                }

                $receiptBefore = ['status' => $changeDebtReceipt->status];
                $changeDebtReceipt->markReversed();

                app(RecordAuditEvent::class)->execute(
                    category: 'customer_value',
                    event: 'pos_change_debt_payment_reversed',
                    source: $changeDebtReceipt,
                    before: $receiptBefore,
                    after: ['status' => 'reversed'],
                    branchId: (int) $sale->branch_id,
                    storeId: (int) $sale->store_id,
                    reasonText: $reason,
                    metadata: [
                        'sale_id' => $sale->id,
                        'customer_id' => $changeDebtReceipt->customer_id,
                        'amount' => (string) $changeDebtReceipt->amount,
                    ],
                );
            }

            if ($changeDebtCashIn !== null) {
                $reversalKey = 'POS-CHANGE-DEBT-CASH-REVERSAL:'.$sale->id;
                $existingCashReversal = CashMovement::query()->where('idempotency_key', $reversalKey)->first();
                if ($existingCashReversal === null) {
                    if ($shift === null || $shift->status !== ShiftState::Open) {
                        throw new InvalidArgumentException(
                            str_starts_with(app()->getLocale(), 'ar')
                                ? 'لا يمكن عكس حركة نقدية باقي الفاتورة بعد إغلاق الوردية.'
                                : __('Cannot reverse the shift cash movement after the shift is closed.'),
                        );
                    }

                    $negativeAmount = bcsub('0', (string) $changeDebtCashIn->amount, 2);
                    $cashReversal = CashMovement::query()->create([
                        'shift_id' => $shift->getKey(),
                        'cash_drawer_id' => $shift->getAttribute('cash_drawer_id'),
                        'branch_id' => $shift->getAttribute('branch_id'),
                        'store_id' => $shift->getAttribute('store_id'),
                        'movement_type' => CashMovement::TYPE_CASH_OUT,
                        'amount' => $negativeAmount,
                        'reason' => __('Reversal of customer debt paid from change of sale :number', ['number' => $sale->document_number]),
                        'reference' => 'sale-reversal:'.$sale->document_number,
                        'idempotency_key' => $reversalKey,
                        'created_by' => $actor->id,
                        'approved_by' => $actor->id,
                        'approved_at' => now(),
                    ]);
                    $changeDebtCashReversalId = $cashReversal->id;
                } else {
                    $changeDebtCashReversalId = $existingCashReversal->id;
                }
            }

            $treasuryPaymentReversalIds = [];
            $paymentIds = $sale->payments->pluck('id')->all();
            if ($paymentIds !== []) {
                $treasuryTransactions = CashTransaction::query()
                    ->with('cashAccount')
                    ->where('source_type', SalePayment::class)
                    ->whereIn('source_id', $paymentIds)
                    ->where('transaction_type', 'pos_sale')
                    ->whereNull('reversal_of_id')
                    ->lockForUpdate()
                    ->get();

                $cashTxAction = app(RecordCashTransactionAction::class);
                foreach ($treasuryTransactions as $tx) {
                    if ($tx->cashAccount === null) {
                        continue;
                    }
                    $existingReversal = CashTransaction::query()->where('reversal_of_id', $tx->id)->first();
                    if ($existingReversal !== null) {
                        $treasuryPaymentReversalIds[] = $existingReversal->id;

                        continue;
                    }
                    $reversal = $cashTxAction->execute(
                        actor: $actor,
                        account: $tx->cashAccount,
                        amount: bcsub('0', (string) $tx->amount, 4),
                        transactionType: 'reversal',
                        description: str_starts_with(app()->getLocale(), 'ar')
                            ? 'عكس مبيعات نقطة البيع — فاتورة '.$sale->document_number
                            : __('Reversal of POS sale payment — invoice :number', ['number' => $sale->document_number]),
                        idempotencyKey: 'sale-payment-reversal:'.$tx->source_id,
                        date: now()->toDateString(),
                        sourceType: SalePayment::class,
                        sourceId: (int) $tx->source_id,
                        reference: 'sale-reversal:'.$sale->document_number,
                        reversalOf: $tx,
                        ability: 'pos_sales.view',
                    );
                    $treasuryPaymentReversalIds[] = $reversal->id;
                }
            }

            $saleMovements = StockMovement::query()
                ->where('source_type', Sale::class)
                ->where('source_id', $sale->id)
                ->where('movement_type', 'sale')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $poster = app(PostInventoryMovement::class);
            $reversalMovementIds = [];
            foreach ($saleMovements as $movement) {
                $qtyToRestore = bcsub('0', (string) $movement->quantity, 6);
                if (bccomp($qtyToRestore, '0', 6) <= 0) {
                    continue;
                }

                $transferValue = ($movement->consumed_cost !== null && bccomp((string) $movement->consumed_cost, '0', 4) >= 0)
                    ? (string) $movement->consumed_cost
                    : null;

                $reversal = $poster->execute(
                    productId: (int) $movement->product_id,
                    storeId: (int) $movement->store_id,
                    quantity: $qtyToRestore,
                    movementType: 'sale_reversal',
                    unitCost: $transferValue !== null ? null : (string) ($movement->unit_cost ?? '0'),
                    idempotencyKey: 'SALE-REVERSAL:'.$sale->id.':MOVEMENT:'.$movement->id,
                    sourceType: Sale::class,
                    sourceId: (int) $sale->id,
                    sourceLineId: $movement->source_line_id !== null ? (int) $movement->source_line_id : null,
                    reversalOfId: (int) $movement->id,
                    batchId: $movement->batch_id !== null ? (int) $movement->batch_id : null,
                    transferValue: $transferValue,
                );
                $reversalMovementIds[] = $reversal->id;
            }

            $before = $sale->only(['status', 'lock_version']);
            $requestId = Context::get('request_id') ?? (string) Str::uuid();
            $reference = new CorrectionReferenceData(
                originalSourceType: $sale->sourceType(),
                originalSourceId: $sale->sourceId(),
                originalSourceVersion: $sale->sourceVersion(),
                originalSourceHash: $sale->sourceHash(),
                correctionType: CorrectionType::Reversal,
                correctionSourceType: $reversalMovementIds !== [] ? StockMovement::class : Sale::class,
                correctionSourceId: $reversalMovementIds !== [] ? (string) min($reversalMovementIds) : (string) $sale->id,
                reason: $reason,
                requestedBy: $actor->id,
                approvedBy: $actor->id,
                branchId: $sale->sourceBranchId(),
                storeId: $sale->sourceStoreId(),
                requestId: $requestId,
                idempotencyKey: 'sale-reversal:'.$sale->id,
                createdAt: now(),
            );

            app(ExecuteCorrection::class)->execute(
                $reference,
                $sale,
                $actor,
                [CorrectionType::Reversal],
                static fn (User $user): bool => true,
                function () use ($sale): Sale {
                    $sale->mutateApprovedDocument([
                        'status' => 'reversed',
                        'lock_version' => ((int) $sale->lock_version) + 1,
                    ]);

                    return $sale;
                },
            );

            app(RecordAuditEvent::class)->execute(
                category: 'retail',
                event: 'reverse_sale',
                source: $sale,
                before: $before,
                after: $sale->only(['status', 'lock_version']),
                branchId: (int) $sale->branch_id,
                storeId: (int) $sale->store_id,
                reasonText: $reason,
                metadata: [
                    'stock_reversed' => $reversalMovementIds !== [],
                    'reversal_movement_ids' => $reversalMovementIds,
                    'customer_id' => $sale->customer_id,
                    'payable_total' => (string) $sale->payable_total,
                    'paid_total' => (string) $sale->paid_total,
                    'change_debt_receipt_reversed' => $changeDebtReceipt !== null,
                    'change_debt_receipt_id' => $changeDebtReceipt?->id,
                    'change_debt_amount' => $changeDebtReceipt !== null ? (string) $changeDebtReceipt->amount : null,
                    'change_debt_cash_reversal_id' => $changeDebtCashReversalId,
                    'treasury_payment_reversal_ids' => $treasuryPaymentReversalIds,
                    'correction_request_id' => $requestId,
                ],
            );

            return $sale->fresh(['lines', 'payments', 'customer', 'shift']);
        });
    }
}
