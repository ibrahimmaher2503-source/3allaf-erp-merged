<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Actions;

use App\Modules\Inventory\Models\InventoryAdjustment;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Platform\Actions\ApprovalRecordTransition;
use App\Modules\Platform\Actions\ApproveRequest;
use App\Modules\Platform\Actions\RecordAuditEvent;
use App\Modules\Platform\Enums\ApprovalState;
use App\Modules\Platform\Models\ApprovalRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

final class ApproveInventoryAdjustmentAction
{
    public function __construct(private readonly AssertInventoryStoreScope $scope) {}

    /**
     * Post an inventory document's stock movements. With `$direct` (owner decision 2026-12-02, approvals
     * removed) anyone who may create inventory documents posts a draft or submitted document immediately,
     * without an approval request or creator/approver separation. Posting rules are unchanged.
     * A bag opening document may also be posted directly by a user who only holds `open_bag`.
     */
    public function execute(int $id, bool $direct = false): InventoryAdjustment
    {
        if ($direct) {
            abort_unless(Gate::any(['inventory_stock_card.create', 'inventory_stock_card.open_bag']), 403);
        } else {
            Gate::authorize('inventory_stock_card.approve');
        }

        return DB::transaction(function () use ($id, $direct): InventoryAdjustment {
            $adjustment = InventoryAdjustment::query()->with(['lines', 'store'])->lockForUpdate()->findOrFail($id);
            $this->scope->execute($adjustment->store_id);
            if ($direct) {
                Gate::authorize($adjustment->bag_opening_rule_id !== null && Gate::denies('inventory_stock_card.create')
                    ? 'inventory_stock_card.open_bag'
                    : 'inventory_stock_card.create');
            }
            if ($adjustment->status === 'approved') {
                return $adjustment->fresh(['store', 'lines.product']);
            }
            if ($adjustment->reason_code === 'opened_bag' && $adjustment->bag_opening_rule_id === null && $adjustment->status !== 'submitted') {
                throw new InvalidArgumentException(__('Use the dedicated bag opening page for this operation.'));
            }
            $directDocument = ($direct && in_array($adjustment->status, ['draft', 'submitted'], true))
                || (in_array($adjustment->adjustment_type, ['entry', 'exit'], true) && $adjustment->status === 'draft');
            if (! $directDocument && $adjustment->status !== 'submitted') {
                throw new InvalidArgumentException(__('Only submitted adjustments can be approved.'));
            }
            if (! $directDocument && $adjustment->created_by === Auth::id() && ! Auth::user()?->canBypassApproval()) {
                throw new InvalidArgumentException(__('The adjustment creator cannot approve the same adjustment.'));
            }
            if ($adjustment->allow_negative) {
                Gate::authorize('inventory_stock_card.override');
            }
            $approvalQuery = ApprovalRecord::query()
                ->where('source_type', 'inventory_adjustments')
                ->where('source_id', (string) $adjustment->id)
                ->where('requested_action', 'approve')
                ->where('approval_state', ApprovalState::Pending->value)
                ->lockForUpdate();
            $approval = $directDocument ? $approvalQuery->first() : $approvalQuery->firstOrFail();
            if ($adjustment->bag_opening_rule_id !== null) {
                app(PostBagOpeningMovements::class)->execute($adjustment);
            } else {
                $poster = app(PostInventoryMovement::class);
                foreach ($adjustment->lines as $line) {
                    $beforeOnHand = (string) (StockBalance::query()->where('product_id', $line->product_id)->where('store_id', $adjustment->store_id)->lockForUpdate()->value('on_hand') ?? '0');
                    $poster->execute($line->product_id, $adjustment->store_id, (string) $line->quantity_delta, 'inventory_'.$adjustment->adjustment_type, $line->unit_cost === null ? null : (string) $line->unit_cost, 'inventory-adjustment:'.$adjustment->id.':'.$line->id, InventoryAdjustment::class, $adjustment->id, $line->id, $adjustment->allow_negative);
                    $afterOnHand = (string) StockBalance::query()->where('product_id', $line->product_id)->where('store_id', $adjustment->store_id)->value('on_hand');
                    $line->update(['before_on_hand' => $beforeOnHand, 'after_on_hand' => $afterOnHand]);
                }
            }
            $before = $adjustment->only(['status', 'lock_version']);
            $adjustment->update(['status' => 'approved', 'approved_by' => Auth::id(), 'approved_at' => now(), 'lock_version' => $adjustment->lock_version + 1]);
            if ($approval !== null && $directDocument) {
                app(ApprovalRecordTransition::class)->execute(record: $approval, state: ApprovalState::Approved, event: 'approval_approved', attributes: ['approver_id' => Auth::id(), 'decision_note' => __('Posted directly.'), 'decided_at' => now()], expectedSourceVersion: $approval->source_version, expectedSourceHash: $approval->source_hash);
            } elseif ($approval !== null) {
                app(ApproveRequest::class)->execute($approval, (string) $before['lock_version'], decisionNote: __('Inventory adjustment and stock movements approved.'));
            }
            app(RecordAuditEvent::class)->execute('inventory', 'approve_inventory_adjustment', $adjustment, $before, $adjustment->only(['status', 'approved_by', 'approved_at', 'lock_version']), branchId: $adjustment->store->branch_id, storeId: $adjustment->store_id, reasonCode: $adjustment->reason_code, reasonText: $adjustment->reason_notes, metadata: ['approval_record_id' => $approval?->id, 'direct_posting' => $directDocument]);

            return $adjustment->fresh(['store', 'lines.product']);
        });
    }
}
