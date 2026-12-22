<?php

declare(strict_types=1);

namespace App\Modules\Purchasing\Actions;

use App\Models\User;
use App\Modules\Platform\Models\Company;
use App\Modules\Platform\Models\PaymentMethod;
use App\Modules\Platform\Models\Store;
use App\Modules\Purchasing\Models\PurchaseInvoice;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Owner decision 2026-12-02: saving a purchase invoice posts it immediately.
 *
 * Save, stock/WAC/payable posting and the optional supplier payment run in one transaction, so a
 * failure (credit limit, negative stock, payment) leaves nothing behind. The form token makes a
 * repeated submit of the same new invoice return the already-posted invoice instead of posting twice.
 */
final class SaveAndPostPurchaseInvoiceAction
{
    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, array<string, mixed>>  $lines
     * @param  array{amount: string, method_id: int, cash_account_id: ?int}|null  $payNow
     */
    public function execute(array $data, array $lines, ?int $id = null, ?int $expectedVersion = null, ?string $formToken = null, ?array $payNow = null): PurchaseInvoice
    {
        Gate::authorize('purchase_invoices.draft');
        if ($payNow !== null) {
            Gate::authorize('purchase_invoices.approve');
        }
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        return DB::transaction(function () use ($actor, $data, $lines, $id, $expectedVersion, $formToken, $payNow): PurchaseInvoice {
            if ($id === null && filled($formToken)) {
                $existing = PurchaseInvoice::query()
                    ->whereIn('store_id', Store::query()->visibleTo($actor)->select('id'))
                    ->where('idempotency_key', $formToken)
                    ->lockForUpdate()
                    ->first();
                if ($existing !== null && $existing->status === 'approved') {
                    return $existing->fresh(['supplier', 'store', 'lines.product']);
                }
                if ($existing !== null) {
                    $id = $existing->id;
                    $expectedVersion = $existing->lock_version;
                }
            }

            $saved = app(SavePurchaseInvoiceAction::class)->execute(
                data: [...$data, 'idempotency_key' => $formToken],
                lines: $lines,
                id: $id,
                expectedVersion: $expectedVersion,
            );
            $posted = app(ApprovePurchaseInvoiceAction::class)->execute($saved->id, $saved->lock_version, directPost: true);

            if ($payNow !== null) {
                $method = PaymentMethod::query()->where('status', 'active')->findOrFail($payNow['method_id']);
                $company = Company::query()->findOrFail((int) $posted->store->company_id);
                $amount = bcadd($payNow['amount'], '0', 2);
                app(RecordSupplierPaymentAction::class)->execute(
                    $actor,
                    $posted->supplier,
                    $method,
                    $amount,
                    [],
                    'PURCHASE-INVOICE-PAY-NOW:'.$posted->id,
                    now()->toDateString(),
                    strtoupper((string) ($posted->currency_code ?: 'EGP')),
                    $payNow['cash_account_id'],
                    $posted->invoice_number,
                    company: $company,
                );
            }

            return $posted;
        });
    }
}
