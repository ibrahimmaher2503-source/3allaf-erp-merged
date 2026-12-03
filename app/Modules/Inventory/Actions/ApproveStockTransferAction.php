<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Actions;

use App\Modules\Inventory\Models\StockTransfer;
use App\Modules\Platform\Actions\ApprovalRecordTransition;
use App\Modules\Platform\Actions\RecordAuditEvent;
use App\Modules\Platform\Enums\ApprovalState;
use App\Modules\Platform\Models\ApprovalRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

final class ApproveStockTransferAction
{
    public function __construct(private readonly AssertInventoryStoreScope $scope) {}

    /** @param array{source_store_id: int, destination_store_id: int, lines: array<int, array{product_id: int, quantity_requested: string, allocations?: array<int|string, string>}>, reason_code?: ?string, notes?: ?string, invoice_reference?: ?string}|null $reviewed */
    public function execute(int $id, ?array $reviewed = null, ?int $expectedVersion = null): StockTransfer
    {
        // Owner decision 2026-12-02: approvals removed; whoever may send transfers finishes an older pending one.
        Gate::authorize('transfers.submit');

        return DB::transaction(function () use ($id, $reviewed, $expectedVersion): StockTransfer {
            $transfer = StockTransfer::query()->with('lines')->lockForUpdate()->findOrFail($id);
            $this->scope->transfer($transfer);
            if ($transfer->status !== 'submitted') {
                throw new InvalidArgumentException(__('Only submitted transfers can be approved.'));
            }
            if ($transfer->source_store_id === $transfer->destination_store_id) {
                throw new InvalidArgumentException(__('Source and destination stores must be different.'));
            }
            $approval = ApprovalRecord::query()
                ->where('source_type', 'stock_transfers')
                ->where('source_id', (string) $transfer->id)
                ->where('requested_action', 'approve')
                ->where('approval_state', ApprovalState::Pending->value)
                ->lockForUpdate()
                ->first();
            if ($expectedVersion !== null && (int) $transfer->lock_version !== $expectedVersion) {
                throw new InvalidArgumentException(__('The transfer changed during review. Reload the review before confirming.'));
            }
            $requestedVersion = (string) $transfer->lock_version;
            if ($reviewed !== null) {
                $transfer = app(UpdateStockTransferDraftAction::class)->saveReviewed(
                    $id, $reviewed['source_store_id'], $reviewed['destination_store_id'], $reviewed['lines'],
                    $reviewed['reason_code'] ?? null, $reviewed['notes'] ?? null, (int) $requestedVersion, $reviewed['invoice_reference'] ?? null,
                );
            }
            $before = $transfer->only(['status', 'lock_version']);
            $transfer->update(['status' => 'approved', 'approved_by' => Auth::id(), 'approved_at' => now(), 'lock_version' => $transfer->lock_version + 1]);
            if ($approval !== null) {
                app(ApprovalRecordTransition::class)->execute(record: $approval, state: ApprovalState::Approved, event: 'approval_approved', attributes: ['approver_id' => Auth::id(), 'decision_note' => __('Posted directly.'), 'decided_at' => now()], expectedSourceVersion: $approval->source_version, expectedSourceHash: $approval->source_hash);
            }
            app(RecordAuditEvent::class)->execute('inventory', 'approve_stock_transfer', $transfer, $before, $transfer->only(['status', 'approved_by', 'approved_at', 'lock_version']), storeId: $transfer->source_store_id, metadata: ['approval_record_id' => $approval?->id, 'direct_post' => true]);

            return app(DispatchStockTransferAction::class)->dispatchApproved($transfer->id);
        });
    }
}
