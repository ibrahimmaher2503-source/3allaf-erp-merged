<?php

declare(strict_types=1);

namespace App\Modules\Purchasing\Actions;

use App\Models\User;
use App\Modules\Platform\Actions\RecordAuditEvent;
use App\Modules\Platform\Enums\ApprovalState;
use App\Modules\Platform\Models\ApprovalRecord;
use App\Modules\Platform\Models\Store;
use App\Modules\Purchasing\Models\PurchaseInvoice;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class SavePurchaseDistributionAction
{
    /** @param array<int, array<int, string|int|float|null>> $matrix */
    public function execute(int $invoiceId, array $matrix, ?int $expectedVersion = null): PurchaseInvoice
    {
        Gate::authorize('purchase_invoices.distribute');
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        return DB::transaction(function () use ($invoiceId, $matrix, $expectedVersion, $actor): PurchaseInvoice {
            $invoice = PurchaseInvoice::query()->with('lines.product')->lockForUpdate()->findOrFail($invoiceId);
            if (! Store::query()->visibleTo($actor)->whereKey($invoice->store_id)->exists()) {
                abort(403);
            }
            if ($expectedVersion !== null && $invoice->lock_version !== $expectedVersion) {
                throw new InvalidArgumentException(__('This invoice was modified in another session. Please reload.'));
            }
            if (! in_array($invoice->status, ['submitted', 'awaiting_distribution'], true)) {
                throw new InvalidArgumentException(__('Only submitted purchase invoices can be allocated.'));
            }
            foreach ($matrix as $destinations) {
                foreach ($destinations as $quantity) {
                    if (filled($quantity) && (! is_numeric($quantity) || (float) $quantity !== 0.0)) {
                        throw ValidationException::withMessages(['distribution' => __('New stock transfers are disabled.')]);
                    }
                }
            }
            $before = $invoice->distributions()->get()->map->only(['purchase_invoice_line_id', 'destination_store_id', 'quantity'])->all();
            $invoice->distributions()->delete();
            $invoice->update(['status' => 'submitted', 'lock_version' => $invoice->lock_version + 1, 'updated_by' => $actor->id]);
            ApprovalRecord::query()
                ->where('source_type', 'purchase_invoices')
                ->where('source_id', (string) $invoice->id)
                ->where('requested_action', 'approve')
                ->where('approval_state', ApprovalState::Pending->value)
                ->update(['source_version' => (string) $invoice->lock_version]);
            app(RecordAuditEvent::class)->execute(category: 'procurement', event: 'save_purchase_distribution', source: $invoice, before: $before, after: $invoice->distributions()->get()->map->only(['purchase_invoice_line_id', 'destination_store_id', 'quantity', 'effective_selling_price'])->all(), storeId: $invoice->store_id);

            return $invoice->fresh(['lines.product', 'distributions.destination', 'distributions.priceList']);
        });
    }
}
