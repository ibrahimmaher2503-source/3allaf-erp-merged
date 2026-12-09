<?php

declare(strict_types=1);

namespace App\Modules\Customer\Actions;

use App\Models\User;
use App\Modules\Customer\Models\Customer;
use App\Modules\Customer\Models\CustomerReceipt;
use App\Modules\Customer\Models\CustomerReceiptAllocation;
use App\Modules\Customer\Support\CustomerBalance;
use App\Modules\Platform\Actions\RecordAuditEvent;
use App\Modules\Retail\Models\CashMovement;
use App\Modules\Retail\Models\PosShift;
use App\Modules\Retail\Models\Sale;
use App\Modules\Retail\Models\SalePayment;
use App\Support\OldestOutstandingAllocator;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Owner-approved Core extension (2026-11-30): at POS checkout the cashier may keep a customer's
 * cash change as payment of that customer's old debt instead of handing it back.
 *
 * The sale itself is posted unchanged. Afterwards, the kept amount — never more than the change and
 * never more than the customer's debt — becomes:
 *  - an approved customer receipt allocated oldest-first to open sale invoices (any remainder stays
 *    unallocated and reduces manual debt through the customer balance), and
 *  - a cash-in movement on the same shift, so the shift's expected cash equals the cash that really
 *    stayed in the drawer (sale applied amount + kept change).
 * Both are idempotent per sale and append-only.
 */
final class CollectPosChangeAsDebtPaymentAction
{
    public function receiptIdempotencyKey(Sale $sale): string
    {
        return 'POS-CHANGE-DEBT:'.$sale->id;
    }

    /** Returns null when nothing was kept (no change, no customer, or no debt). */
    public function execute(User $actor, Sale $sale): ?CustomerReceipt
    {
        abort_unless($actor->can('pos_sales.create'), 403);

        return DB::transaction(function () use ($actor, $sale): ?CustomerReceipt {
            $sale = Sale::query()->with('store.company')->lockForUpdate()->findOrFail($sale->id);
            $existing = CustomerReceipt::query()->where('idempotency_key', $this->receiptIdempotencyKey($sale))->first();
            if ($existing !== null) {
                return $existing;
            }
            if ($sale->status !== 'approved' || $sale->customer_id === null || (int) $sale->cashier_id !== (int) $actor->id) {
                return null;
            }
            $change = bcadd((string) $sale->change_total, '0', 4);
            if (bccomp($change, '0', 4) <= 0) {
                return null;
            }
            $shift = PosShift::query()->lockForUpdate()->find($sale->shift_id);
            if ($shift === null || ! $shift->getAttribute('status')->acceptsActivity()) {
                throw new InvalidArgumentException(__('This shift no longer accepts cash movements.'));
            }
            $customer = Customer::query()->lockForUpdate()->findOrFail($sale->customer_id);
            $balance = app(CustomerBalance::class);
            $debt = $balance->for($customer, (string) $sale->currency_code);
            if (bccomp($debt, '0', 4) <= 0) {
                return null;
            }
            $amount = bccomp($change, $debt, 4) < 0 ? $change : $debt;
            $amountCents = bcadd($amount, '0', 2);
            if (bccomp($amountCents, '0', 2) <= 0) {
                return null;
            }

            $cashPayment = SalePayment::query()->where('sale_id', $sale->id)->get()->first(fn (SalePayment $payment): bool => $payment->isCash());
            if ($cashPayment === null) {
                return null; // change only exists for cash
            }

            $company = $sale->store->company;
            $invoices = $balance->outstandingInvoices($customer, $actor, $company, (string) $sale->currency_code)
                ->reject(fn (Sale $open): bool => (int) $open->id === (int) $sale->id)
                ->map(fn (Sale $open): array => ['id' => (int) $open->id, 'outstanding' => (string) $open->current_outstanding]);
            $allocations = app(OldestOutstandingAllocator::class)->allocate($invoices, $amountCents);

            $key = $this->receiptIdempotencyKey($sale);
            $receipt = CustomerReceipt::query()->create([
                'customer_id' => $customer->id,
                'store_id' => $sale->store_id,
                'payment_method_id' => $cashPayment->payment_method_id,
                'cash_account_id' => null, // the cash stays in the POS drawer; the shift cash-in below carries it
                'shift_id' => $shift->getKey(),
                'receipt_date' => now()->toDateString(),
                'currency_code' => $sale->currency_code,
                'amount' => $amountCents,
                'reference' => $sale->document_number,
                'notes' => __('Kept from the change of sale :number as payment of old debt', ['number' => $sale->document_number]),
                'status' => 'approved',
                'created_by' => $actor->id,
                'approved_by' => $actor->id,
                'approved_at' => now(),
                'idempotency_key' => $key,
                'payload_hash' => hash('sha256', $key.'|'.$amountCents.'|'.json_encode($allocations)),
            ]);
            foreach ($allocations as $saleId => $allocated) {
                CustomerReceiptAllocation::query()->create(['customer_receipt_id' => $receipt->id, 'sale_id' => $saleId, 'amount' => $allocated]);
            }

            CashMovement::query()->create([
                'shift_id' => $shift->getKey(),
                'cash_drawer_id' => $shift->getAttribute('cash_drawer_id'),
                'branch_id' => $shift->getAttribute('branch_id'),
                'store_id' => $shift->getAttribute('store_id'),
                'movement_type' => CashMovement::TYPE_CASH_IN,
                'amount' => $amountCents,
                'reason' => __('Customer debt paid from the change of sale :number', ['number' => $sale->document_number]),
                'reference' => 'customer-receipt:'.$receipt->public_id,
                'idempotency_key' => 'POS-CHANGE-DEBT-CASH:'.$sale->id,
                'created_by' => $actor->id,
                'approved_by' => $actor->id,
                'approved_at' => now(),
            ]);

            app(RecordAuditEvent::class)->execute('customer_value', 'pos_change_kept_as_debt_payment', $receipt,
                after: ['sale_id' => $sale->id, 'customer_id' => $customer->id, 'change' => $change, 'debt_before' => $debt, 'amount' => $amountCents, 'allocations' => $allocations],
                branchId: $sale->branch_id, storeId: $sale->store_id, metadata: ['actor_id' => $actor->id, 'idempotency_key' => $key]);

            return $receipt->load('allocations');
        }, 5);
    }

    /** Amount of this sale's change that was kept as debt payment (0 when none). */
    public function keptFor(Sale $sale): string
    {
        return (string) (CustomerReceipt::query()
            ->where('idempotency_key', $this->receiptIdempotencyKey($sale))
            ->where('status', 'approved')
            ->value('amount') ?? '0');
    }
}
