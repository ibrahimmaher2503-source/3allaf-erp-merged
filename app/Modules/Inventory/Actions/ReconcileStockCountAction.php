<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Actions;

use App\Modules\Inventory\Models\InventoryAdjustment;
use App\Modules\Inventory\Models\InventoryAdjustmentLine;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Models\StockCount;
use App\Modules\Inventory\Support\StockCountReconciliation;
use App\Modules\Platform\Actions\ApprovalRecordTransition;
use App\Modules\Platform\Actions\ApproveRequest;
use App\Modules\Platform\Actions\RecordAuditEvent;
use App\Modules\Platform\Enums\ApprovalState;
use App\Modules\Platform\Models\ApprovalRecord;
use App\Modules\Platform\Models\Store;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

final class ReconcileStockCountAction
{
    public function __construct(private readonly AssertInventoryStoreScope $scope) {}

    /**
     * Settle a submitted stocktake. With `$direct` (owner decision 2026-12-02, approvals removed) the
     * submitter settles it immediately: no approval request, no counter/approver separation.
     */
    public function execute(int $id, bool $direct = false): StockCount
    {
        if ($direct) {
            Gate::authorize('stock_counts.submit');
        } else {
            Gate::authorize('stock_counts.approve');
            Gate::authorize('stock_counts.post_adjustment');
        }

        return DB::transaction(function () use ($id, $direct): StockCount {
            $count = StockCount::query()->with(['lines', 'locations'])->lockForUpdate()->findOrFail($id);
            if ($count->status === 'reconciled') {
                throw new InvalidArgumentException(__('This stocktake has already been settled.'));
            }
            if ($count->status !== 'submitted') {
                throw new InvalidArgumentException(__('Only submitted stock counts can be reconciled.'));
            }
            if (! $direct && ! Auth::user()?->canBypassApproval() && $count->members()->where('user_id', Auth::id())->where('role', 'counter')->exists()) {
                throw new InvalidArgumentException(__('A stock counter cannot approve a session in which they participated.'));
            }
            foreach ($count->lines as $line) {
                $this->scope->execute((int) $line->store_id);
                StockBalance::query()->where('product_id', $line->product_id)->where('store_id', $line->store_id)->lockForUpdate()->first();
                if (! $line->is_counted) {
                    continue;
                }
                $line->update(app(StockCountReconciliation::class)->calculate($count, $line));
            }
            $approvalQuery = ApprovalRecord::query()->where('source_type', 'stock_counts')->where('source_id', (string) $count->id)->where('requested_action', 'reconcile')->where('approval_state', ApprovalState::Pending->value)->lockForUpdate();
            $approval = $direct ? $approvalQuery->first() : $approvalQuery->firstOrFail();
            $adjustmentIds = [];
            foreach ($count->lines->groupBy('store_id') as $storeId => $lines) {
                if ($lines->filter(fn ($line): bool => $line->is_counted && $line->variance_quantity !== null && bccomp((string) $line->variance_quantity, '0', 6) !== 0)->isEmpty()) {
                    continue;
                }
                $adjustment = InventoryAdjustment::query()->create(['adjustment_number' => app(AllocateStockTransferNumberAction::class)->executeFor(Store::query()->findOrFail($storeId), 'inventory_adjustment'), 'store_id' => $storeId, 'adjustment_type' => 'count_adjustment', 'status' => 'approved', 'reason_code' => 'count_variance', 'reason_notes' => __('Approved stock-count session :session reconciliation.', ['session' => $count->count_number]), 'allow_negative' => false, 'created_by' => $count->created_by, 'submitted_by' => $count->manager_id, 'approved_by' => Auth::id(), 'submitted_at' => $count->submitted_at, 'approved_at' => now(), 'idempotency_key' => 'COUNT-ADJUSTMENT:'.$count->id.':'.$storeId, 'lock_version' => 2, 'notes' => __('Generated from an approved multi-location count session.')]);
                $adjustmentIds[] = $adjustment->id;
                foreach ($lines as $line) {
                    if (! $line->is_counted || $line->variance_quantity === null || bccomp((string) $line->variance_quantity, '0', 6) === 0) {
                        continue;
                    }$adjustmentLine = InventoryAdjustmentLine::query()->create(['inventory_adjustment_id' => $adjustment->id, 'product_id' => $line->product_id, 'quantity_delta' => $line->variance_quantity, 'unit_cost' => null, 'before_on_hand' => $line->expected_quantity, 'after_on_hand' => bcadd((string) $line->expected_quantity, (string) $line->variance_quantity, 6)]);
                    app(PostInventoryMovement::class)->execute($line->product_id, (int) $storeId, (string) $line->variance_quantity, 'count_reconciliation', null, 'COUNT-MOVEMENT:'.$count->id.':'.$line->id, StockCount::class, $count->id, $adjustmentLine->id);
                }
            }
            $before = $count->only(['status', 'lock_version']);
            $count->update(['status' => 'reconciled', 'approved_by' => Auth::id(), 'reconciled_at' => now(), 'lock_version' => $count->lock_version + 1]);
            if ($direct && $approval !== null) {
                app(ApprovalRecordTransition::class)->execute(record: $approval, state: ApprovalState::Approved, event: 'approval_approved', attributes: ['approver_id' => Auth::id(), 'decision_note' => __('Posted directly.'), 'decided_at' => now()], expectedSourceVersion: $approval->source_version, expectedSourceHash: $approval->source_hash);
            } elseif (! $direct) {
                app(ApproveRequest::class)->execute($approval, (string) $before['lock_version'], decisionNote: __('Stock-count reconciliation approved.'));
            }
            app(RecordAuditEvent::class)->execute('inventory', 'reconcile_stock_count_session', $count, $before, $count->only(['status', 'approved_by', 'reconciled_at', 'lock_version']), branchId: $count->branch_id, metadata: ['adjustment_ids' => $adjustmentIds, 'location_ids' => $count->locations->pluck('store_id')->all()]);

            return $count->fresh(['locations.store', 'lines.product']);
        });
    }
}
