<?php

declare(strict_types=1);

namespace App\Modules\Purchasing\Support;

use App\Models\User;
use App\Modules\Catalog\Models\Supplier;
use App\Modules\Platform\Models\Company;
use App\Modules\Platform\Models\Store;
use App\Modules\Purchasing\Models\PurchaseInvoice;
use App\Modules\Purchasing\Models\PurchaseReturn;
use App\Modules\Purchasing\Models\SupplierAccountAdjustment;
use App\Modules\Purchasing\Models\SupplierPayment;
use Illuminate\Support\Collection;
use InvalidArgumentException;

final class SupplierBalance
{
    /** @return numeric-string */
    public function for(Supplier $supplier, string $currencyCode = 'EGP'): string
    {
        return $this->accountSummary($supplier, $currencyCode)['balance'];
    }

    /**
     * Direct running-balance account totals for a supplier without requiring invoice allocations.
     *
     * @return array{invoices: numeric-string, returns: numeric-string, payments: numeric-string, debits: numeric-string, credits: numeric-string, balance: numeric-string}
     */
    public function accountSummary(Supplier $supplier, string $currencyCode = 'EGP'): array
    {
        $currencyCode = $this->currency($currencyCode);
        $invoices = bcadd((string) PurchaseInvoice::query()->where('supplier_id', $supplier->id)->where('status', 'approved')->where($this->invoiceCurrency($currencyCode))->sum('total_amount'), '0', 4);
        $returns = bcadd((string) PurchaseReturn::query()->where('supplier_id', $supplier->id)->where('status', 'approved')->whereHas('purchaseInvoice', fn ($query) => $query->where($this->invoiceCurrency($currencyCode)))->sum('total_amount'), '0', 4);
        $payments = bcadd((string) SupplierPayment::query()->where('supplier_id', $supplier->id)->where('currency_code', $currencyCode)->where('status', 'approved')->sum('amount'), '0', 4);
        $debits = bcadd((string) SupplierAccountAdjustment::query()->where('supplier_id', $supplier->id)->where('currency_code', $currencyCode)->where('status', 'approved')->where('direction', 'debit')->sum('amount'), '0', 4);
        $credits = bcadd((string) SupplierAccountAdjustment::query()->where('supplier_id', $supplier->id)->where('currency_code', $currencyCode)->where('status', 'approved')->where('direction', 'credit')->sum('amount'), '0', 4);
        $balance = bcsub(bcadd(bcsub($invoices, $returns, 4), $debits, 4), bcadd($payments, $credits, 4), 4);

        return compact('invoices', 'returns', 'payments', 'debits', 'credits', 'balance');
    }

    /**
     * Preload the per-invoice sums used by paidForInvoice() and outstandingForInvoice(), so a list of
     * invoices costs four aggregate subqueries instead of four queries per row. Results are unchanged.
     *
     * @template TBuilder of \Illuminate\Database\Eloquent\Builder
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public static function withInvoiceSums($query)
    {
        return $query
            ->withSum(['supplierReturns as approved_returns_sum' => fn ($returns) => $returns->where('status', 'approved')], 'total_amount')
            ->withSum(['supplierAccountAdjustments as approved_debits_sum' => fn ($adjustments) => $adjustments->where('status', 'approved')->where('direction', 'debit')], 'amount')
            ->withSum(['supplierAccountAdjustments as approved_credits_sum' => fn ($adjustments) => $adjustments->where('status', 'approved')->where('direction', 'credit')], 'amount')
            ->withSum(['supplierPaymentAllocations as approved_paid_sum' => fn ($allocations) => $allocations->whereHas('payment', fn ($payment) => $payment->where('status', 'approved'))], 'amount');
    }

    /** @return numeric-string */
    public function paidForInvoice(PurchaseInvoice $invoice): string
    {
        $paid = $this->preloaded($invoice, 'approved_paid_sum')
            ?? (string) $invoice->supplierPaymentAllocations()->whereHas('payment', fn ($query) => $query->where('status', 'approved'))->sum('amount');

        return bcadd($paid, '0', 4);
    }

    /** @return numeric-string */
    public function outstandingForInvoice(PurchaseInvoice $invoice): string
    {
        if ($invoice->status !== 'approved') {
            return '0.0000';
        }
        $returns = $this->preloaded($invoice, 'approved_returns_sum') ?? (string) $invoice->supplierReturns()->where('status', 'approved')->sum('total_amount');
        $debits = $this->preloaded($invoice, 'approved_debits_sum') ?? (string) $invoice->supplierAccountAdjustments()->where('status', 'approved')->where('direction', 'debit')->sum('amount');
        $credits = $this->preloaded($invoice, 'approved_credits_sum') ?? (string) $invoice->supplierAccountAdjustments()->where('status', 'approved')->where('direction', 'credit')->sum('amount');

        return bcsub(bcadd(bcsub((string) $invoice->total_amount, $returns, 4), $debits, 4), bcadd($this->paidForInvoice($invoice), $credits, 4), 4);
    }

    /** A sum preloaded by withInvoiceSums(), or null when the invoice was loaded without it. */
    private function preloaded(PurchaseInvoice $invoice, string $attribute): ?string
    {
        if (! array_key_exists($attribute, $invoice->getAttributes())) {
            return null;
        }

        return (string) ($invoice->getAttributes()[$attribute] ?? '0');
    }

    public function paymentStatusForInvoice(PurchaseInvoice $invoice): string
    {
        if (bccomp($this->outstandingForInvoice($invoice), '0', 4) <= 0) {
            return 'paid';
        }

        return bccomp($this->paidForInvoice($invoice), '0', 4) > 0 ? 'partially_paid' : 'unpaid';
    }

    /**
     * Oldest first by snapshotted due date, then document date and invoice id.
     * Invoices without a due date follow due-dated invoices.
     *
     * @return Collection<int, PurchaseInvoice>
     */
    public function outstandingInvoices(Supplier $supplier, User $actor, Company $company, string $currencyCode = 'EGP'): Collection
    {
        $currencyCode = $this->currency($currencyCode);
        $storeIds = Store::query()->visibleTo($actor)->where('company_id', $company->id)->select('id');

        return PurchaseInvoice::query()
            ->where('supplier_id', $supplier->id)
            ->whereIn('store_id', $storeIds)
            ->where('status', 'approved')
            ->where($this->invoiceCurrency($currencyCode))
            ->with('store')
            ->orderByRaw('CASE WHEN due_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('due_date')
            ->orderBy('invoice_date')
            ->orderBy('id')
            ->get()
            ->each(function (PurchaseInvoice $invoice): void {
                $paid = $this->paidForInvoice($invoice);
                $outstanding = $this->outstandingForInvoice($invoice);
                $invoice->setAttribute('current_paid', $paid);
                $invoice->setAttribute('current_outstanding', $outstanding);
                $invoice->setAttribute('current_payment_status', bccomp($outstanding, '0', 4) <= 0 ? 'paid' : (bccomp($paid, '0', 4) > 0 ? 'partially_paid' : 'unpaid'));
            })
            ->filter(fn (PurchaseInvoice $invoice): bool => bccomp((string) $invoice->current_outstanding, '0', 4) > 0)
            ->values();
    }

    private function currency(string $currencyCode): string
    {
        $currencyCode = strtoupper(trim($currencyCode));
        if (! preg_match('/^[A-Z]{3}$/', $currencyCode)) {
            throw new InvalidArgumentException(__('Currency code must contain three letters.'));
        }

        return $currencyCode;
    }

    private function invoiceCurrency(string $currencyCode): \Closure
    {
        return static fn ($query) => $query->where('currency_code', $currencyCode)->when($currencyCode === 'EGP', fn ($currency) => $currency->orWhereNull('currency_code'));
    }
}
