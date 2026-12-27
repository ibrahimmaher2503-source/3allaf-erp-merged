<?php

declare(strict_types=1);

namespace App\Modules\Purchasing\Actions;

use App\Models\User;
use App\Modules\Platform\Actions\RecordAuditEvent;
use App\Modules\Platform\Models\Company;
use App\Modules\Platform\Models\PaymentMethod;
use App\Modules\Platform\Models\Store;
use App\Modules\Purchasing\Models\PurchaseInvoice;
use App\Modules\Purchasing\Models\SupplierPayment;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class AdjustPurchaseInvoicePaymentAction
{
    /**
     * Adjust ONLY the cash payment linked to an approved purchase invoice without touching
     * invoice lines, warehouse stock, or WAC — works even after goods have been sold.
     *
     * @param  array{amount: string, method_id: int, cash_account_id: ?int}|null  $newPayNow
     * @return array{invoice: PurchaseInvoice, reversed_payment: ?SupplierPayment, new_payment: ?SupplierPayment}
     */
    public function execute(int $invoiceId, string $reason, ?array $newPayNow = null): array
    {
        Gate::authorize('purchase_invoices.approve');
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        $reason = trim($reason);
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException(
                str_starts_with(app()->getLocale(), 'ar')
                    ? 'يرجى إدخال سبب تعديل واضح لا يقل عن 3 أحرف.'
                    : __('A reason of at least 3 characters is required.'),
            );
        }

        return DB::transaction(function () use ($actor, $invoiceId, $reason, $newPayNow): array {
            $visibleStoreIds = Store::query()->visibleTo($actor)->select('id');
            $invoice = PurchaseInvoice::query()
                ->whereIn('store_id', $visibleStoreIds)
                ->with(['supplier', 'store'])
                ->lockForUpdate()
                ->findOrFail($invoiceId);

            if ($invoice->status !== 'approved') {
                throw new InvalidArgumentException(__('Only approved invoices can have their cash payment adjusted.'));
            }

            $reversed = app(ReverseLinkedPurchasePaymentAction::class)->execute(
                $actor,
                $invoice,
                $reason,
                ability: 'purchase_invoices.approve',
            );

            $created = null;
            if ($newPayNow !== null) {
                $method = PaymentMethod::query()->where('status', 'active')->findOrFail((int) $newPayNow['method_id']);
                $company = Company::query()->findOrFail((int) $invoice->store->company_id);
                $amount = bcadd((string) $newPayNow['amount'], '0', 2);
                $key = SupplierPayment::INVOICE_PAY_NOW_PREFIX.$invoice->id.':adj:'.Str::uuid();

                $created = app(RecordSupplierPaymentAction::class)->execute(
                    $actor,
                    $invoice->supplier,
                    $method,
                    $amount,
                    [],
                    $key,
                    now()->toDateString(),
                    strtoupper((string) ($invoice->currency_code ?: 'EGP')),
                    $newPayNow['cash_account_id'] ?? null,
                    $invoice->invoice_number,
                    notes: $reason,
                    company: $company,
                );
            }

            app(RecordAuditEvent::class)->execute(
                category: 'procurement',
                event: 'adjust_purchase_invoice_payment',
                source: $invoice,
                before: [
                    'payment_id' => $reversed?->id,
                    'amount' => $reversed ? (string) $reversed->amount : '0.00',
                ],
                after: [
                    'payment_id' => $created?->id,
                    'amount' => $created ? (string) $created->amount : '0.00',
                ],
                storeId: $invoice->store_id,
                reasonText: $reason,
            );

            return [
                'invoice' => $invoice,
                'reversed_payment' => $reversed,
                'new_payment' => $created,
            ];
        }, 5);
    }
}
