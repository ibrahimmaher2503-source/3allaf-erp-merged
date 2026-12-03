<?php

declare(strict_types=1);

namespace App\Modules\Purchasing\Actions;

use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\Supplier;
use App\Modules\Inventory\Actions\AllocateStockTransferNumberAction;
use App\Modules\Inventory\Actions\PostInventoryMovement;
use App\Modules\Inventory\Models\StockTransfer;
use App\Modules\Platform\Actions\ApprovalRecordTransition;
use App\Modules\Platform\Actions\ApproveRequest;
use App\Modules\Platform\Actions\RecordAuditEvent;
use App\Modules\Platform\Enums\ApprovalState;
use App\Modules\Platform\Models\ApprovalRecord;
use App\Modules\Platform\Models\Store;
use App\Modules\Purchasing\Models\PurchaseInvoice;
use App\Modules\Purchasing\Models\PurchaseInvoiceLine;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Purchasing\Models\PurchaseOrderLine;
use App\Modules\Purchasing\Models\StockBalance;
use App\Modules\Purchasing\Models\StockMovement;
use App\Modules\Purchasing\Services\PurchaseInvoiceCalculator;
use App\Modules\Purchasing\Support\SupplierBalance;
use App\Support\ProductQuantity;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

final class ApprovePurchaseInvoiceAction
{
    /**
     * Post a purchase invoice: stock, WAC, product card and supplier payable.
     *
     * The default path approves a submitted invoice from the approval workflow. With `$directPost`
     * (owner decision 2026-12-02) a draft is posted immediately by anyone allowed to save purchase
     * invoices: no approval request, no creator/approver separation. Posting rules are identical.
     */
    public function execute(int $id, ?int $expectedVersion = null, bool $directPost = false): PurchaseInvoice
    {
        Gate::authorize($directPost ? 'purchase_invoices.draft' : 'purchase_invoices.approve');

        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);
        $actorId = (int) $actor->getAuthIdentifier();

        return DB::transaction(function () use ($actor, $actorId, $id, $expectedVersion, $directPost): PurchaseInvoice {
            $visibleStoreIds = Store::query()->visibleTo($actor)->select('id');
            $invoice = PurchaseInvoice::query()
                ->whereIn('store_id', $visibleStoreIds)
                ->with(['lines.distributions', 'lines.product', 'charges'])
                ->lockForUpdate()
                ->findOrFail($id);
            if ($invoice->status === 'approved') {
                return $invoice->fresh(['supplier', 'store', 'lines.product']);
            }
            if ($expectedVersion !== null && $invoice->lock_version !== $expectedVersion) {
                throw new InvalidArgumentException(__('This invoice was modified in another session. Please reload before approving.'));
            }
            $postableStatuses = $directPost ? ['draft', 'awaiting_distribution', 'submitted'] : ['awaiting_distribution', 'submitted'];
            if (! in_array($invoice->status, $postableStatuses, true)) {
                throw new InvalidArgumentException(__('Only submitted purchase invoices can be approved.'));
            }
            if ($invoice->lines->isEmpty()) {
                throw new InvalidArgumentException(__('A purchase invoice must contain at least one line item.'));
            }
            if (! $directPost && $invoice->created_by === $actorId && ! $actor->canBypassPurchaseInvoiceApproval()) {
                throw new InvalidArgumentException(__('The invoice creator cannot approve the same invoice.'));
            }
            $receivingStore = Store::query()->visibleTo($actor)->where('status', 'active')->lockForUpdate()->findOrFail($invoice->store_id);

            $before = $invoice->only(['invoice_number', 'status', 'total_amount', 'lock_version']);
            $approvalQuery = ApprovalRecord::query()
                ->where('source_type', 'purchase_invoices')
                ->where('source_id', (string) $invoice->id)
                ->where('requested_action', 'approve')
                ->where('approval_state', ApprovalState::Pending->value)
                ->lockForUpdate();
            // Direct posting has no approval request; a legacy pending one is closed below.
            $approval = $directPost ? $approvalQuery->first() : $approvalQuery->firstOrFail();
            $this->snapshotLandedCost($invoice);
            $supplier = Supplier::query()->lockForUpdate()->findOrFail($invoice->supplier_id);
            $this->validateSupplierCreditLimit($invoice, $supplier);
            $this->snapshotSupplierTerms($invoice, $supplier);
            $invoice->load('lines.distributions');
            Product::query()->whereKey($invoice->lines->pluck('product_id'))->orderBy('id')->lockForUpdate()->get();
            $this->validateBusinessRules($invoice);

            $number = $invoice->invoice_number ?: app(AllocatePurchaseInvoiceNumberAction::class)->execute($receivingStore);
            foreach ($invoice->lines as $line) {
                $this->postLine($invoice, $line, $actorId);
                if ($this->compare($line->quantity, '0') > 0) {
                    $this->updateProductCard($invoice, $line, $actorId);
                }
            }
            $this->createDestinationTransfers($invoice, $actorId);
            $this->updatePurchaseOrderState($invoice);

            $invoice->update([
                'invoice_number' => $number,
                'status' => 'approved',
                'approved_at' => now(),
                'approved_by' => $actorId,
                'lock_version' => $invoice->lock_version + 1,
            ]);
            if (bccomp((string) $invoice->total_amount, '0', 4) > 0) {
                app(PostSupplierPayableEntryAction::class)->execute($invoice->supplier_id, $invoice->store_id, 'purchase_invoice', $invoice->id, (string) $invoice->total_amount, $actorId);
            }
            foreach ($invoice->lines as $line) {
                if ($this->compare($line->quantity, '0') > 0) {
                    app(SyncSupplierProductAssociation::class)->recordApprovedPrice($invoice, $line, $actorId);
                }
            }
            if ($directPost) {
                if ($approval !== null) {
                    app(ApprovalRecordTransition::class)->execute(record: $approval, state: ApprovalState::Approved, event: 'approval_approved', attributes: ['approver_id' => $actorId, 'decision_note' => __('Purchase invoice posted directly.'), 'decided_at' => now()], expectedSourceVersion: $approval->source_version, expectedSourceHash: $approval->source_hash);
                }
            } else {
                app(ApproveRequest::class)->execute($approval, (string) $before['lock_version'], decisionNote: __('Purchase invoice and stock receipt approved.'));
            }
            app(RecordAuditEvent::class)->execute(category: 'procurement', event: $directPost ? 'post_purchase_invoice' : 'approve_purchase_invoice', source: $invoice, before: $before, after: $invoice->only(['invoice_number', 'status', 'approved_at', 'approved_by', 'lock_version']), storeId: $invoice->store_id, metadata: ['stock_posted' => true, 'wac_posted' => true, 'direct_post' => $directPost, 'approval_record_id' => $approval?->id]);

            return $invoice->fresh(['supplier', 'store', 'lines.product']);
        });
    }

    private function validateBusinessRules(PurchaseInvoice $invoice): void
    {
        foreach ($invoice->lines as $line) {
            $idempotencyKey = 'purchase-invoice:'.$invoice->id.':line:'.$line->id;
            if (StockMovement::query()->where('idempotency_key', $idempotencyKey)->exists()) {
                continue;
            }
            ProductQuantity::normalize($line->quantity, 'quantity', true, decimalPlaces: 6);
            $distributed = $line->distributions->reduce(fn (string $total, $allocation): string => $this->add($total, $allocation->quantity, 6), '0');
            if ($this->compare($distributed, $line->quantity) > 0) {
                throw new InvalidArgumentException(__('Distribution cannot exceed the accepted quantity.'));
            }
            foreach ($line->distributions as $allocation) {
                if ($this->compare($allocation->quantity, '0') <= 0 || (int) $allocation->destination_store_id === (int) $invoice->store_id
                    || ! Store::query()->whereKey($allocation->destination_store_id)->where('status', 'active')->where('company_id', $invoice->store->company_id)->exists()) {
                    throw new InvalidArgumentException(__('Distribution destinations and quantities are invalid.'));
                }
            }
            if ($this->compare($line->quantity, '0') === 0) {
                continue;
            }

            $balance = StockBalance::query()->where('product_id', $line->product_id)->where('store_id', $invoice->store_id)->lockForUpdate()->first();
            $onHand = $balance->on_hand ?? '0';
            if ($this->compare($onHand, '0') < 0) {
                throw new InvalidArgumentException(__('Negative on-hand balance must be reconciled before receiving.'));
            }

            $quantity = $this->decimal($line->quantity);
            $lineCost = $this->decimal($line->subtotal);
            $newQuantity = $this->add($onHand, $quantity, 6);
            $newValue = $this->add($balance->total_value ?? '0', $lineCost, 4);
            $this->divide($newValue, $newQuantity, 4);
            $this->divide($lineCost, $quantity, 4);
        }

        $this->validatePurchaseOrderRules($invoice);
    }

    private function createDestinationTransfers(PurchaseInvoice $invoice, int $actorId): void
    {
        $poster = app(PostInventoryMovement::class);
        foreach ($invoice->distributions->groupBy('destination_store_id') as $destinationId => $allocations) {
            $transfer = StockTransfer::query()->where('purchase_invoice_id', $invoice->id)->where('destination_store_id', $destinationId)->lockForUpdate()->first();
            if ($transfer !== null) {
                if ($transfer->status !== 'in_transit') {
                    throw new InvalidArgumentException(__('The linked destination transfer is not in the expected state.'));
                }

                continue;
            }
            $transfer = StockTransfer::query()->create([
                'purchase_invoice_id' => $invoice->id,
                'transfer_number' => app(AllocateStockTransferNumberAction::class)->execute($invoice->store),
                'source_store_id' => $invoice->store_id,
                'destination_store_id' => (int) $destinationId,
                'status' => 'approved',
                'reason_code' => 'purchase_distribution',
                'requested_by' => $actorId,
                'approved_by' => $actorId,
                'approved_at' => now(),
                'idempotency_key' => 'purchase-distribution:'.$invoice->id.':destination:'.$destinationId,
                'notes' => __('Automatically created from approved purchase invoice :invoice.', ['invoice' => $invoice->invoice_number ?: $invoice->id]),
            ]);
            foreach ($allocations as $allocation) {
                $line = $invoice->lines->firstWhere('id', $allocation->purchase_invoice_line_id);
                if (! $line) {
                    throw new InvalidArgumentException(__('The distribution contains a line outside this invoice.'));
                }
                $unitCost = (string) ($line->inventory_unit_cost ?? $this->divide($line->subtotal, $line->quantity, 6));
                $transferLine = $transfer->lines()->create(['product_id' => $line->product_id, 'quantity_requested' => $allocation->quantity, 'quantity_dispatched' => 0, 'quantity_received' => 0, 'unit_cost' => $unitCost]);
                $quantity = $this->decimal($allocation->quantity);
                $poster->execute($line->product_id, $invoice->store_id, '-'.$quantity, 'transfer_dispatch', $unitCost, 'PURCHASE-TRANSFER-DISPATCH:'.$transfer->id.':'.$transferLine->id, StockTransfer::class, $transfer->id, $transferLine->id);
                $poster->adjustInTransit($line->product_id, (int) $destinationId, $quantity);
                $transferLine->mutateApprovedParentLine(['quantity_dispatched' => $quantity]);
            }
            $transfer->mutateApprovedDocument(['status' => 'in_transit', 'dispatched_by' => $actorId, 'dispatched_at' => now(), 'lock_version' => $transfer->lock_version + 1]);
            app(RecordAuditEvent::class)->execute('inventory', 'dispatch_purchase_distribution_transfer', $transfer, ['status' => 'approved'], $transfer->only(['status', 'dispatched_by', 'dispatched_at', 'lock_version']), storeId: $invoice->store_id, metadata: ['purchase_invoice_id' => $invoice->id, 'destination_store_id' => (int) $destinationId]);
        }
    }

    private function updateProductCard(PurchaseInvoice $invoice, PurchaseInvoiceLine $line, int $actorId): void
    {
        $product = Product::query()->lockForUpdate()->findOrFail($line->product_id);
        $before = ['average_cost' => $product->average_cost, 'sale_price' => $product->sale_price];
        $line->update(['previous_product_cost' => $product->average_cost, 'previous_base_consumer_price' => $product->sale_price]);
        $product->update(['average_cost' => $line->inventory_unit_cost ?? $line->unit_cost, 'sale_price' => $line->base_consumer_price, 'lock_version' => $product->lock_version + 1]);
        app(RecordAuditEvent::class)->execute(category: 'catalog', event: 'purchase_invoice_update_product_cost_and_base_price', source: $product, before: $before, after: ['average_cost' => $product->average_cost, 'sale_price' => $product->sale_price], storeId: $invoice->store_id, metadata: ['purchase_invoice_id' => $invoice->id, 'purchase_invoice_line_id' => $line->id, 'actor_id' => $actorId]);
    }

    private function postLine(PurchaseInvoice $invoice, PurchaseInvoiceLine $line, int $actorId): void
    {
        $idempotencyKey = 'purchase-invoice:'.$invoice->id.':line:'.$line->id;
        if (StockMovement::query()->where('idempotency_key', $idempotencyKey)->exists()) {
            return;
        }
        if ($this->compare($line->quantity, '0') === 0) {
            $line->update(['quantity_received' => 0]);

            return;
        }

        $balance = StockBalance::query()->where('product_id', $line->product_id)->where('store_id', $invoice->store_id)->lockForUpdate()->first();
        if ($balance === null) {
            $balance = StockBalance::query()->create(['product_id' => $line->product_id, 'store_id' => $invoice->store_id, 'on_hand' => 0, 'reserved' => 0, 'in_transit' => 0, 'average_cost' => 0, 'total_value' => 0, 'version' => 0]);
            $balance = StockBalance::query()->whereKey($balance->id)->lockForUpdate()->firstOrFail();
        }
        if ($this->compare($balance->on_hand, '0') < 0) {
            throw new InvalidArgumentException(__('Negative on-hand balance must be reconciled before receiving.'));
        }

        $quantity = $this->decimal($line->quantity);
        $lineCost = $this->add($line->subtotal, $line->allocated_charge_amount ?? '0', 4);
        $newQuantity = $this->add($balance->on_hand, $quantity, 6);
        $newValue = $this->add($balance->total_value, $lineCost, 4);
        $newAverage = $this->divide($newValue, $newQuantity, 4);

        StockMovement::query()->create([
            'product_id' => $line->product_id,
            'store_id' => $invoice->store_id,
            'movement_type' => 'purchase_receipt',
            'quantity' => $quantity,
            'unit_cost' => $line->inventory_unit_cost ?? $this->divide($lineCost, $quantity, 6),
            'total_cost' => $lineCost,
            'consumed_cost' => 0,
            'source_type' => PurchaseInvoice::class,
            'source_id' => $invoice->id,
            'source_line_id' => $line->id,
            'idempotency_key' => $idempotencyKey,
            'posted_at' => now(),
            'created_by' => $actorId,
        ]);
        $balance->update(['on_hand' => $newQuantity, 'average_cost' => $newAverage, 'total_value' => $newValue, 'version' => $balance->version + 1]);
        $line->update(['quantity_received' => $quantity]);
    }

    private function snapshotLandedCost(PurchaseInvoice $invoice): void
    {
        $charges = $invoice->charges->reduce(
            fn (string $total, $charge): string => $charge->accounting_treatment === 'landed_cost'
                ? $this->add($total, $charge->amount, 4)
                : $total,
            '0.0000',
        );
        // [merge rajeh] Receiving may accept zero of a line; only accepted lines carry landed cost.
        $acceptedLines = $invoice->lines->filter(fn (PurchaseInvoiceLine $line): bool => $this->compare($line->quantity, '0') > 0);
        if ($acceptedLines->isEmpty()) {
            if ($this->compare($charges, '0') > 0) {
                throw new InvalidArgumentException(__('Landed cost requires purchase lines with a positive goods subtotal.'));
            }

            return;
        }
        $allocations = app(PurchaseInvoiceCalculator::class)->allocateLandedCost(
            $acceptedLines->values()->map(fn (PurchaseInvoiceLine $line): array => [
                'id' => (int) $line->id,
                'subtotal' => (string) $line->subtotal,
                'quantity' => (string) $line->quantity,
            ])->all(),
            $charges,
        );

        foreach ($allocations as $allocation) {
            PurchaseInvoiceLine::query()->whereKey($allocation['id'])->update([
                'allocated_charge_amount' => $allocation['allocated_charge_amount'],
                'inventory_unit_cost' => $allocation['inventory_unit_cost'],
            ]);
        }
    }

    private function validateSupplierCreditLimit(PurchaseInvoice $invoice, Supplier $supplier): void
    {
        if ($supplier->credit_limit === null) {
            return;
        }

        $outstanding = app(SupplierBalance::class)->for($supplier, (string) ($invoice->currency_code ?: 'EGP'));
        $projected = $this->add($outstanding, $invoice->total_amount, 4);
        if ($this->compare($projected, $supplier->credit_limit) > 0) {
            throw new InvalidArgumentException(__('Supplier credit limit would be exceeded by this invoice.'));
        }
    }

    private function snapshotSupplierTerms(PurchaseInvoice $invoice, Supplier $supplier): void
    {
        $creditDays = $supplier->credit_days;
        $invoiceDate = $invoice->invoice_date?->copy() ?? now()->startOfDay();
        $dueDate = $invoiceDate->copy()->addDays((int) ($creditDays ?? 0));

        $invoice->update([
            'payment_terms_snapshot' => $supplier->payment_terms,
            'payment_policy_snapshot' => $supplier->payment_policy,
            'credit_days_snapshot' => $creditDays,
            'credit_limit_snapshot' => $supplier->credit_limit,
            'due_date' => $dueDate->toDateString(),
            'terms_snapshot_at' => now(),
        ]);
    }

    private function updatePurchaseOrderState(PurchaseInvoice $invoice): void
    {
        if (! $invoice->purchase_order_id) {
            return;
        }
        $order = PurchaseOrder::query()
            ->whereKey($invoice->purchase_order_id)
            ->where('store_id', $invoice->store_id)
            ->where('supplier_id', $invoice->supplier_id)
            ->with('lines')
            ->lockForUpdate()
            ->firstOrFail();
        foreach ($invoice->lines as $line) {
            if (! $line->purchase_order_line_id) {
                continue;
            }
            $poLine = PurchaseOrderLine::query()
                ->where('purchase_order_id', $order->id)
                ->where('product_id', $line->product_id)
                ->whereKey($line->purchase_order_line_id)
                ->lockForUpdate()
                ->first();
            if (! $poLine) {
                throw new InvalidArgumentException(__('The invoice line is not linked to the selected purchase order.'));
            }
            // Paid units count against the ordered quantity; free bonus units against the ordered bonus.
            $newReceived = $this->add($poLine->quantity_received, $line->paidQuantity(), 6);
            $newBonusReceived = $this->add($poLine->bonus_quantity_received ?? '0', $line->bonus_quantity ?? '0', 6);
            if ($this->compare($newReceived, $poLine->quantity_ordered) > 0 || $this->compare($newBonusReceived, $poLine->bonus_quantity ?? '0') > 0) {
                throw new InvalidArgumentException(__('Over-receipt is not allowed by the approved policy.'));
            }
            $poLine->mutateApprovedParentLine(['quantity_received' => $newReceived, 'bonus_quantity_received' => $newBonusReceived]);
        }
        $allReceived = $order->lines()->whereColumn('quantity_received', '<', 'quantity_ordered')->doesntExist();
        $someReceived = $order->lines()->where('quantity_received', '>', 0)->exists();
        $order->mutateApprovedDocument([
            'receiving_status' => $allReceived ? 'fully_received' : ($someReceived ? 'partially_received' : 'not_received'),
            'lock_version' => $order->lock_version + 1,
        ]);
    }

    private function validatePurchaseOrderRules(PurchaseInvoice $invoice): void
    {
        if (! $invoice->purchase_order_id) {
            foreach ($invoice->lines as $line) {
                if ($line->purchase_order_line_id) {
                    throw new InvalidArgumentException(__('The invoice line is not linked to the selected purchase order.'));
                }
            }

            return;
        }

        $order = PurchaseOrder::query()
            ->whereKey($invoice->purchase_order_id)
            ->where('store_id', $invoice->store_id)
            ->where('supplier_id', $invoice->supplier_id)
            ->lockForUpdate()
            ->firstOrFail();
        foreach ($invoice->lines as $line) {
            if (! $line->purchase_order_line_id) {
                continue;
            }
            $poLine = PurchaseOrderLine::query()
                ->where('purchase_order_id', $order->id)
                ->whereKey($line->purchase_order_line_id)
                ->lockForUpdate()
                ->first();
            if (! $poLine) {
                throw new InvalidArgumentException(__('The invoice line is not linked to the selected purchase order.'));
            }
            if ((int) $poLine->product_id !== (int) $line->product_id) {
                throw new InvalidArgumentException(__('The invoice line product does not match the selected purchase-order line.'));
            }
            $newReceived = $this->add($poLine->quantity_received, $line->paidQuantity(), 6);
            $newBonusReceived = $this->add($poLine->bonus_quantity_received ?? '0', $line->bonus_quantity ?? '0', 6);
            if ($this->compare($newReceived, $poLine->quantity_ordered) > 0 || $this->compare($newBonusReceived, $poLine->bonus_quantity ?? '0') > 0) {
                throw new InvalidArgumentException(__('Over-receipt is not allowed by the approved policy.'));
            }
        }
    }

    /** @return numeric-string */
    private function decimal(mixed $value): string
    {
        $value = trim((string) $value);
        if (! preg_match('/^-?\d+(?:\.\d+)?$/', $value)) {
            throw new InvalidArgumentException(__('Invalid decimal value.'));
        }

        // @phpstan-ignore argument.type
        return bcadd($value, '0', 6);
    }

    /** @return numeric-string */
    private function add(mixed $left, mixed $right, int $scale): string
    {
        return bcadd($this->decimal($left), $this->decimal($right), $scale);
    }

    private function compare(mixed $left, mixed $right): int
    {
        return bccomp($this->decimal($left), $this->decimal($right), 6);
    }

    /** @return numeric-string */
    private function divide(mixed $left, mixed $right, int $scale): string
    {
        if ($this->compare($right, '0') === 0) {
            throw new InvalidArgumentException(__('Division by zero is not allowed.'));
        }

        return bcdiv($this->decimal($left), $this->decimal($right), $scale);
    }
}
