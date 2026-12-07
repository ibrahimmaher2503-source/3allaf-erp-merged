<?php

declare(strict_types=1);

namespace App\Modules\Retail\Actions;

use App\Models\User;
use App\Modules\Inventory\Actions\PostInventoryMovement;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Platform\Actions\ExecuteCorrection;
use App\Modules\Platform\Actions\RecordAuditEvent;
use App\Modules\Platform\Data\CorrectionReferenceData;
use App\Modules\Platform\Enums\CorrectionType;
use App\Modules\Retail\Models\PosShift;
use App\Modules\Retail\Models\Sale;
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
                    'correction_request_id' => $requestId,
                ],
            );

            return $sale->fresh(['lines', 'payments', 'customer', 'shift']);
        });
    }
}
