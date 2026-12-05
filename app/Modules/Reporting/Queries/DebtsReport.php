<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Queries;

use App\Models\User;
use App\Modules\Catalog\Models\Supplier;
use App\Modules\Customer\Models\Customer;
use App\Modules\Customer\Models\CustomerAccountAdjustment;
use App\Modules\Customer\Models\CustomerReceipt;
use App\Modules\Platform\Models\Store;
use App\Modules\Purchasing\Models\PurchaseInvoice;
use App\Modules\Purchasing\Models\PurchaseReturn;
use App\Modules\Purchasing\Models\SupplierAccountAdjustment;
use App\Modules\Purchasing\Models\SupplierPaymentAllocation;
use App\Modules\Retail\Models\RetailReturn;
use App\Modules\Retail\Models\Sale;
use App\Modules\Retail\Models\SalePayment;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

final class DebtsReport
{
    // A Gift Card payout has its own ledger; a zero debt reduction is intentional (matches CustomerBalance).
    private const RETURN_CREDIT_SQL = "CASE WHEN retail_returns.settlement_type <> 'gift_card' AND retail_returns.ar_reduction_value = 0 AND retail_returns.actual_refund_value = 0 THEN retail_returns.settlement_value ELSE retail_returns.ar_reduction_value END";

    /**
     * Batched, zero-N+1 customer debt aging/period report matching CustomerBalance semantics.
     *
     * @return array{
     *     summary: array<string, mixed>,
     *     filtered_totals: array<string, string>,
     *     rows: list<array<string, mixed>>
     * }
     */
    public function customersReport(
        User $actor,
        ?string $fromDate = null,
        ?string $toDate = null,
        string $search = '',
        string $balanceFilter = 'indebted',
        string $currencyCode = 'EGP',
    ): array {
        abort_unless(
            $actor->can('customers.view') && $actor->can('pos_sales.view') && $actor->can('pos_sales.payment_view'),
            403
        );

        $currencyCode = $this->normalizeCurrency($currencyCode);
        [$fromDate, $toDate] = $this->normalizeDateRange($fromDate, $toDate);

        $customers = Customer::query()
            ->visibleTo($actor)
            ->orderBy('name_ar')
            ->get(['id', 'public_id', 'name_ar', 'name_en', 'phone_display', 'status', 'credit_limit']);

        if ($customers->isEmpty()) {
            return $this->emptyReport();
        }

        $customerIds = $customers->pluck('id')->all();
        $visibleStoreIds = Store::query()->visibleTo($actor)->select('id');
        $baseSales = Sale::query()
            ->visibleTo($actor)
            ->whereIn('customer_id', $customerIds)
            ->where('currency_code', $currencyCode)
            ->where('status', 'approved');
        $saleIdsSubquery = (clone $baseSales)->select('id');

        $salesDateExpr = 'COALESCE(DATE(sales.approved_at), DATE(sales.created_at))';
        $returnsDateExpr = 'COALESCE(DATE(retail_returns.completed_at), DATE(retail_returns.created_at))';
        $receiptsDateExpr = 'customer_receipts.receipt_date';
        $adjustmentsDateExpr = 'customer_account_adjustments.adjustment_date';

        $salesAgg = $this->groupedPeriodTotals(
            clone $baseSales,
            'customer_id',
            'sales.payable_total',
            $salesDateExpr,
            $fromDate,
            $toDate
        );

        $salePaymentsAgg = $this->groupedPeriodTotals(
            SalePayment::query()
                ->join('sales', 'sales.id', '=', 'sale_payments.sale_id')
                ->whereIn('sale_payments.sale_id', clone $saleIdsSubquery),
            'sales.customer_id',
            'sale_payments.amount',
            $salesDateExpr,
            $fromDate,
            $toDate
        );

        $returnsAgg = $this->groupedPeriodTotals(
            RetailReturn::query()
                ->join('sales', 'sales.id', '=', 'retail_returns.source_sale_id')
                ->whereIn('retail_returns.source_sale_id', clone $saleIdsSubquery)
                ->where('retail_returns.status', 'completed'),
            'sales.customer_id',
            self::RETURN_CREDIT_SQL,
            $returnsDateExpr,
            $fromDate,
            $toDate
        );

        $receiptsAgg = $this->groupedPeriodTotals(
            CustomerReceipt::query()
                ->whereIn('customer_id', $customerIds)
                ->where('currency_code', $currencyCode)
                ->where('status', 'approved')
                ->whereIn('store_id', $visibleStoreIds),
            'customer_id',
            'customer_receipts.amount',
            $receiptsDateExpr,
            $fromDate,
            $toDate
        );

        $adjustmentsAgg = $this->groupedCustomerAdjustments(
            $customerIds,
            clone $saleIdsSubquery,
            $adjustmentsDateExpr,
            $fromDate,
            $toDate
        );

        $allRows = [];
        foreach ($customers as $customer) {
            $id = (int) $customer->id;
            $s = $salesAgg[$id] ?? null;
            $sp = $salePaymentsAgg[$id] ?? null;
            $r = $returnsAgg[$id] ?? null;
            $rc = $receiptsAgg[$id] ?? null;
            $adj = $adjustmentsAgg[$id] ?? null;

            $opening = bcsub(
                bcsub(
                    bcsub((string) ($s['opening'] ?? '0'), (string) ($sp['opening'] ?? '0'), 4),
                    (string) ($r['opening'] ?? '0'),
                    4
                ),
                (string) ($rc['opening'] ?? '0'),
                4
            );
            $opening = bcadd($opening, (string) ($adj['opening_net'] ?? '0'), 4);

            $periodCharges = bcadd((string) ($s['period'] ?? '0'), (string) ($adj['period_pos'] ?? '0'), 4);
            $periodPayments = bcadd(
                bcadd(
                    bcadd((string) ($sp['period'] ?? '0'), (string) ($r['period'] ?? '0'), 4),
                    (string) ($rc['period'] ?? '0'),
                    4
                ),
                (string) ($adj['period_neg'] ?? '0'),
                4
            );
            $periodNet = bcsub($periodCharges, $periodPayments, 4);
            $ending = bcsub(bcadd($opening, $periodCharges, 4), $periodPayments, 4);

            $lastActivity = $this->maxDate([
                $s['last_date'] ?? null,
                $sp['last_date'] ?? null,
                $r['last_date'] ?? null,
                $rc['last_date'] ?? null,
                $adj['last_date'] ?? null,
            ]);

            $allRows[] = [
                'id' => $id,
                'code' => (string) ($customer->public_id ?? '#'.$id),
                'name_ar' => (string) ($customer->name_ar ?? ''),
                'name_en' => (string) ($customer->name_en ?? ''),
                'phone' => (string) ($customer->phone_display ?? ''),
                'status' => (string) ($customer->status ?? ''),
                'credit_limit' => (string) ($customer->credit_limit ?? '0.0000'),
                'opening_balance' => $opening,
                'period_charges' => $periodCharges,
                'period_payments' => $periodPayments,
                'period_net' => $periodNet,
                'ending_balance' => $ending,
                'last_activity_date' => $lastActivity,
            ];
        }

        return $this->finalizeReport($allRows, $search, $balanceFilter);
    }

    /**
     * Batched, zero-N+1 supplier debt report matching SupplierBalance::for() semantics.
     *
     * @return array{
     *     summary: array<string, mixed>,
     *     filtered_totals: array<string, string>,
     *     rows: list<array<string, mixed>>
     * }
     */
    public function suppliersReport(
        User $actor,
        ?string $fromDate = null,
        ?string $toDate = null,
        string $search = '',
        string $balanceFilter = 'indebted',
        string $currencyCode = 'EGP',
    ): array {
        abort_unless(
            $actor->can('suppliers.view') || $actor->can('purchase_invoices_supplier_returns.view'),
            403
        );

        $currencyCode = $this->normalizeCurrency($currencyCode);
        [$fromDate, $toDate] = $this->normalizeDateRange($fromDate, $toDate);

        $suppliers = Supplier::query()
            ->orderBy('name_ar')
            ->get(['id', 'code', 'name_ar', 'name_en', 'phone', 'status', 'credit_limit']);

        if ($suppliers->isEmpty()) {
            return $this->emptyReport();
        }

        $supplierIds = $suppliers->pluck('id')->all();
        $invoiceCurrency = $this->invoiceCurrencyClosure($currencyCode, 'purchase_invoices');

        $invoiceDateExpr = 'COALESCE(purchase_invoices.invoice_date, DATE(purchase_invoices.approved_at), DATE(purchase_invoices.created_at))';
        $returnDateExpr = 'COALESCE(purchase_returns.return_date, DATE(purchase_returns.approved_at), DATE(purchase_returns.created_at))';
        $paymentDateExpr = 'supplier_payments.payment_date';
        $adjustmentDateExpr = 'supplier_account_adjustments.adjustment_date';

        $invoicesAgg = $this->groupedPeriodTotals(
            PurchaseInvoice::query()
                ->whereIn('supplier_id', $supplierIds)
                ->where('status', 'approved')
                ->where($invoiceCurrency),
            'purchase_invoices.supplier_id',
            'purchase_invoices.total_amount',
            $invoiceDateExpr,
            $fromDate,
            $toDate
        );

        $returnsAgg = $this->groupedPeriodTotals(
            PurchaseReturn::query()
                ->join('purchase_invoices', 'purchase_invoices.id', '=', 'purchase_returns.purchase_invoice_id')
                ->whereNull('purchase_invoices.deleted_at')
                ->whereIn('purchase_returns.supplier_id', $supplierIds)
                ->where('purchase_returns.status', 'approved')
                ->where($invoiceCurrency),
            'purchase_returns.supplier_id',
            'purchase_returns.total_amount',
            $returnDateExpr,
            $fromDate,
            $toDate
        );

        $paymentsAgg = $this->groupedPeriodTotals(
            SupplierPaymentAllocation::query()
                ->join('supplier_payments', 'supplier_payments.id', '=', 'supplier_payment_allocations.supplier_payment_id')
                ->whereIn('supplier_payments.supplier_id', $supplierIds)
                ->where('supplier_payments.currency_code', $currencyCode)
                ->where('supplier_payments.status', 'approved'),
            'supplier_payments.supplier_id',
            'supplier_payment_allocations.amount',
            $paymentDateExpr,
            $fromDate,
            $toDate
        );

        $adjustmentsAgg = $this->groupedSupplierAdjustments(
            $supplierIds,
            $currencyCode,
            $adjustmentDateExpr,
            $fromDate,
            $toDate
        );

        $allRows = [];
        foreach ($suppliers as $supplier) {
            $id = (int) $supplier->id;
            $inv = $invoicesAgg[$id] ?? null;
            $ret = $returnsAgg[$id] ?? null;
            $pay = $paymentsAgg[$id] ?? null;
            $adj = $adjustmentsAgg[$id] ?? null;

            $opening = bcsub(
                bcsub((string) ($inv['opening'] ?? '0'), (string) ($ret['opening'] ?? '0'), 4),
                (string) ($pay['opening'] ?? '0'),
                4
            );
            $opening = bcsub(
                bcadd($opening, (string) ($adj['opening_debit'] ?? '0'), 4),
                (string) ($adj['opening_credit'] ?? '0'),
                4
            );

            $periodCharges = bcadd((string) ($inv['period'] ?? '0'), (string) ($adj['period_debit'] ?? '0'), 4);
            $periodPayments = bcadd(
                bcadd((string) ($pay['period'] ?? '0'), (string) ($ret['period'] ?? '0'), 4),
                (string) ($adj['period_credit'] ?? '0'),
                4
            );
            $periodNet = bcsub($periodCharges, $periodPayments, 4);
            $ending = bcsub(bcadd($opening, $periodCharges, 4), $periodPayments, 4);

            $lastActivity = $this->maxDate([
                $inv['last_date'] ?? null,
                $ret['last_date'] ?? null,
                $pay['last_date'] ?? null,
                $adj['last_date'] ?? null,
            ]);

            $allRows[] = [
                'id' => $id,
                'code' => (string) ($supplier->code ?? '#'.$id),
                'name_ar' => (string) ($supplier->name_ar ?: $supplier->name_en),
                'name_en' => (string) ($supplier->name_en ?? ''),
                'phone' => (string) ($supplier->phone ?? ''),
                'status' => (string) ($supplier->status ?? ''),
                'credit_limit' => (string) ($supplier->credit_limit ?? '0.0000'),
                'opening_balance' => $opening,
                'period_charges' => $periodCharges,
                'period_payments' => $periodPayments,
                'period_net' => $periodNet,
                'ending_balance' => $ending,
                'last_activity_date' => $lastActivity,
            ];
        }

        return $this->finalizeReport($allRows, $search, $balanceFilter);
    }

    /**
     * Chronological debt movement statement for a single visible customer within the selected period.
     *
     * @return array{
     *     party: array<string, mixed>,
     *     opening_balance: string,
     *     period_charges: string,
     *     period_payments: string,
     *     ending_balance: string,
     *     entries: list<array<string, mixed>>,
     *     truncated_count: int
     * }|null
     */
    public function customerStatement(
        User $actor,
        int $customerId,
        ?string $fromDate = null,
        ?string $toDate = null,
        string $currencyCode = 'EGP',
    ): ?array {
        abort_unless(
            $actor->can('customers.view') && $actor->can('pos_sales.view') && $actor->can('pos_sales.payment_view'),
            403
        );

        $currencyCode = $this->normalizeCurrency($currencyCode);
        [$fromDate, $toDate] = $this->normalizeDateRange($fromDate, $toDate);

        $customer = Customer::query()
            ->visibleTo($actor)
            ->find($customerId, ['id', 'public_id', 'name_ar', 'name_en', 'phone_display', 'status', 'credit_limit']);

        if (! $customer instanceof Customer) {
            return null;
        }

        $visibleStoreIds = Store::query()->visibleTo($actor)->select('id');
        $baseSales = Sale::query()
            ->visibleTo($actor)
            ->where('customer_id', $customer->id)
            ->where('currency_code', $currencyCode)
            ->where('status', 'approved');
        $saleIdsSubquery = (clone $baseSales)->select('id');

        $salesDateExpr = 'COALESCE(DATE(sales.approved_at), DATE(sales.created_at))';
        $returnsDateExpr = 'COALESCE(DATE(retail_returns.completed_at), DATE(retail_returns.created_at))';
        $receiptsDateExpr = 'customer_receipts.receipt_date';
        $adjustmentsDateExpr = 'customer_account_adjustments.adjustment_date';

        $openingBalance = '0.0000';
        if ($fromDate !== null) {
            $salesAgg = $this->groupedPeriodTotals(clone $baseSales, 'customer_id', 'sales.payable_total', $salesDateExpr, $fromDate, $toDate);
            $paymentsAgg = $this->groupedPeriodTotals(
                SalePayment::query()->join('sales', 'sales.id', '=', 'sale_payments.sale_id')->whereIn('sale_payments.sale_id', clone $saleIdsSubquery),
                'sales.customer_id',
                'sale_payments.amount',
                $salesDateExpr,
                $fromDate,
                $toDate
            );
            $returnsAgg = $this->groupedPeriodTotals(
                RetailReturn::query()->join('sales', 'sales.id', '=', 'retail_returns.source_sale_id')->whereIn('retail_returns.source_sale_id', clone $saleIdsSubquery)->where('retail_returns.status', 'completed'),
                'sales.customer_id',
                self::RETURN_CREDIT_SQL,
                $returnsDateExpr,
                $fromDate,
                $toDate
            );
            $receiptsAgg = $this->groupedPeriodTotals(
                CustomerReceipt::query()->where('customer_id', $customer->id)->where('currency_code', $currencyCode)->where('status', 'approved')->whereIn('store_id', $visibleStoreIds),
                'customer_id',
                'customer_receipts.amount',
                $receiptsDateExpr,
                $fromDate,
                $toDate
            );
            $adjAgg = $this->groupedCustomerAdjustments([$customer->id], clone $saleIdsSubquery, $adjustmentsDateExpr, $fromDate, $toDate);

            $cid = (int) $customer->id;
            $openingBalance = bcsub(
                bcsub(
                    bcsub((string) ($salesAgg[$cid]['opening'] ?? '0'), (string) ($paymentsAgg[$cid]['opening'] ?? '0'), 4),
                    (string) ($returnsAgg[$cid]['opening'] ?? '0'),
                    4
                ),
                (string) ($receiptsAgg[$cid]['opening'] ?? '0'),
                4
            );
            $openingBalance = bcadd($openingBalance, (string) ($adjAgg[$cid]['opening_net'] ?? '0'), 4);
        }

        $entries = [];

        $salesQuery = (clone $baseSales);
        $this->applyDateWindow($salesQuery, $salesDateExpr, $fromDate, $toDate);
        foreach ($salesQuery->selectRaw("sales.id, sales.document_number, sales.payable_total, sales.notes, {$salesDateExpr} AS doc_date, COALESCE(sales.approved_at, sales.created_at) AS sort_ts")->get() as $sale) {
            if (bccomp((string) $sale->payable_total, '0', 4) === 0) {
                continue;
            }
            $entries[] = [
                'date' => (string) $sale->doc_date,
                'sort_ts' => (string) ($sale->sort_ts ?? $sale->doc_date),
                'sort_rank' => 10,
                'type' => 'sale',
                'reference' => (string) ($sale->document_number ?: '#'.$sale->id),
                'notes' => (string) ($sale->notes ?? ''),
                'debit' => bcadd((string) $sale->payable_total, '0', 4),
                'credit' => '0.0000',
            ];
        }

        $salePaymentsQuery = SalePayment::query()
            ->join('sales', 'sales.id', '=', 'sale_payments.sale_id')
            ->whereIn('sale_payments.sale_id', clone $saleIdsSubquery);
        $this->applyDateWindow($salePaymentsQuery, $salesDateExpr, $fromDate, $toDate);
        foreach ($salePaymentsQuery->selectRaw("sale_payments.id, sales.document_number, sale_payments.method_code, sale_payments.amount, {$salesDateExpr} AS doc_date, COALESCE(sales.approved_at, sale_payments.created_at) AS sort_ts")->get() as $payment) {
            if (bccomp((string) $payment->amount, '0', 4) === 0) {
                continue;
            }
            $entries[] = [
                'date' => (string) $payment->doc_date,
                'sort_ts' => (string) ($payment->sort_ts ?? $payment->doc_date),
                'sort_rank' => 20,
                'type' => 'sale_payment',
                'reference' => (string) ($payment->document_number ?: '#'.$payment->id),
                'notes' => (string) ($payment->method_code ?? ''),
                'debit' => '0.0000',
                'credit' => bcadd((string) $payment->amount, '0', 4),
            ];
        }

        $returnsQuery = RetailReturn::query()
            ->join('sales', 'sales.id', '=', 'retail_returns.source_sale_id')
            ->whereIn('retail_returns.source_sale_id', clone $saleIdsSubquery)
            ->where('retail_returns.status', 'completed');
        $this->applyDateWindow($returnsQuery, $returnsDateExpr, $fromDate, $toDate);
        foreach ($returnsQuery->selectRaw('retail_returns.id, retail_returns.return_number, retail_returns.reason, '.self::RETURN_CREDIT_SQL." AS credit_val, {$returnsDateExpr} AS doc_date, COALESCE(retail_returns.completed_at, retail_returns.created_at) AS sort_ts")->get() as $ret) {
            if (bccomp((string) $ret->credit_val, '0', 4) <= 0) {
                continue;
            }
            $entries[] = [
                'date' => (string) $ret->doc_date,
                'sort_ts' => (string) ($ret->sort_ts ?? $ret->doc_date),
                'sort_rank' => 30,
                'type' => 'return',
                'reference' => (string) ($ret->return_number ?: '#'.$ret->id),
                'notes' => (string) ($ret->reason ?? ''),
                'debit' => '0.0000',
                'credit' => bcadd((string) $ret->credit_val, '0', 4),
            ];
        }

        $receiptsQuery = CustomerReceipt::query()
            ->where('customer_id', $customer->id)
            ->where('currency_code', $currencyCode)
            ->where('status', 'approved')
            ->whereIn('store_id', $visibleStoreIds);
        $this->applyDateWindow($receiptsQuery, $receiptsDateExpr, $fromDate, $toDate);
        foreach ($receiptsQuery->selectRaw("id, public_id, reference, notes, amount, {$receiptsDateExpr} AS doc_date, COALESCE(approved_at, created_at) AS sort_ts")->get() as $receipt) {
            if (bccomp((string) $receipt->amount, '0', 4) === 0) {
                continue;
            }
            $entries[] = [
                'date' => (string) $receipt->doc_date,
                'sort_ts' => (string) ($receipt->sort_ts ?? $receipt->doc_date),
                'sort_rank' => 40,
                'type' => 'receipt',
                'reference' => (string) ($receipt->reference ?: $receipt->public_id ?: '#'.$receipt->id),
                'notes' => (string) ($receipt->notes ?? ''),
                'debit' => '0.0000',
                'credit' => bcadd((string) $receipt->amount, '0', 4),
            ];
        }

        $adjustmentsQuery = CustomerAccountAdjustment::query()
            ->where('customer_id', $customer->id)
            ->where('status', 'approved')
            ->where(fn (Builder $q) => $q->whereNull('sale_id')->orWhereIn('sale_id', clone $saleIdsSubquery));
        $this->applyDateWindow($adjustmentsQuery, $adjustmentsDateExpr, $fromDate, $toDate);
        foreach ($adjustmentsQuery->selectRaw("id, reference, reason, amount, {$adjustmentsDateExpr} AS doc_date, COALESCE(approved_at, created_at) AS sort_ts")->get() as $adj) {
            $amt = bcadd((string) $adj->amount, '0', 4);
            if (bccomp($amt, '0', 4) === 0) {
                continue;
            }
            $isPositive = bccomp($amt, '0', 4) > 0;
            $entries[] = [
                'date' => (string) $adj->doc_date,
                'sort_ts' => (string) ($adj->sort_ts ?? $adj->doc_date),
                'sort_rank' => 50,
                'type' => 'adjustment',
                'reference' => (string) ($adj->reference ?: '#'.$adj->id),
                'notes' => (string) ($adj->reason ?? ''),
                'debit' => $isPositive ? $amt : '0.0000',
                'credit' => $isPositive ? '0.0000' : ltrim($amt, '-'),
            ];
        }

        return $this->buildStatementPayload(
            [
                'id' => (int) $customer->id,
                'code' => (string) ($customer->public_id ?? '#'.$customer->id),
                'name_ar' => (string) ($customer->name_ar ?? ''),
                'name_en' => (string) ($customer->name_en ?? ''),
                'phone' => (string) ($customer->phone_display ?? ''),
            ],
            $openingBalance,
            $entries
        );
    }

    /**
     * Chronological debt movement statement for a single supplier within the selected period.
     *
     * @return array{
     *     party: array<string, mixed>,
     *     opening_balance: string,
     *     period_charges: string,
     *     period_payments: string,
     *     ending_balance: string,
     *     entries: list<array<string, mixed>>,
     *     truncated_count: int
     * }|null
     */
    public function supplierStatement(
        User $actor,
        int $supplierId,
        ?string $fromDate = null,
        ?string $toDate = null,
        string $currencyCode = 'EGP',
    ): ?array {
        abort_unless(
            $actor->can('suppliers.view') || $actor->can('purchase_invoices_supplier_returns.view'),
            403
        );

        $currencyCode = $this->normalizeCurrency($currencyCode);
        [$fromDate, $toDate] = $this->normalizeDateRange($fromDate, $toDate);

        $supplier = Supplier::query()->find($supplierId, ['id', 'code', 'name_ar', 'name_en', 'phone']);
        if (! $supplier instanceof Supplier) {
            return null;
        }

        $invoiceCurrency = $this->invoiceCurrencyClosure($currencyCode, 'purchase_invoices');
        $invoiceDateExpr = 'COALESCE(purchase_invoices.invoice_date, DATE(purchase_invoices.approved_at), DATE(purchase_invoices.created_at))';
        $returnDateExpr = 'COALESCE(purchase_returns.return_date, DATE(purchase_returns.approved_at), DATE(purchase_returns.created_at))';
        $paymentDateExpr = 'supplier_payments.payment_date';
        $adjustmentDateExpr = 'supplier_account_adjustments.adjustment_date';

        $openingBalance = '0.0000';
        if ($fromDate !== null) {
            $invoicesAgg = $this->groupedPeriodTotals(
                PurchaseInvoice::query()->where('supplier_id', $supplier->id)->where('status', 'approved')->where($invoiceCurrency),
                'purchase_invoices.supplier_id',
                'purchase_invoices.total_amount',
                $invoiceDateExpr,
                $fromDate,
                $toDate
            );
            $returnsAgg = $this->groupedPeriodTotals(
                PurchaseReturn::query()->join('purchase_invoices', 'purchase_invoices.id', '=', 'purchase_returns.purchase_invoice_id')->whereNull('purchase_invoices.deleted_at')->where('purchase_returns.supplier_id', $supplier->id)->where('purchase_returns.status', 'approved')->where($invoiceCurrency),
                'purchase_returns.supplier_id',
                'purchase_returns.total_amount',
                $returnDateExpr,
                $fromDate,
                $toDate
            );
            $paymentsAgg = $this->groupedPeriodTotals(
                SupplierPaymentAllocation::query()->join('supplier_payments', 'supplier_payments.id', '=', 'supplier_payment_allocations.supplier_payment_id')->where('supplier_payments.supplier_id', $supplier->id)->where('supplier_payments.currency_code', $currencyCode)->where('supplier_payments.status', 'approved'),
                'supplier_payments.supplier_id',
                'supplier_payment_allocations.amount',
                $paymentDateExpr,
                $fromDate,
                $toDate
            );
            $adjAgg = $this->groupedSupplierAdjustments([$supplier->id], $currencyCode, $adjustmentDateExpr, $fromDate, $toDate);

            $sid = (int) $supplier->id;
            $openingBalance = bcsub(
                bcsub((string) ($invoicesAgg[$sid]['opening'] ?? '0'), (string) ($returnsAgg[$sid]['opening'] ?? '0'), 4),
                (string) ($paymentsAgg[$sid]['opening'] ?? '0'),
                4
            );
            $openingBalance = bcsub(
                bcadd($openingBalance, (string) ($adjAgg[$sid]['opening_debit'] ?? '0'), 4),
                (string) ($adjAgg[$sid]['opening_credit'] ?? '0'),
                4
            );
        }

        $entries = [];

        $invoicesQuery = PurchaseInvoice::query()
            ->where('supplier_id', $supplier->id)
            ->where('status', 'approved')
            ->where($invoiceCurrency);
        $this->applyDateWindow($invoicesQuery, $invoiceDateExpr, $fromDate, $toDate);
        foreach ($invoicesQuery->selectRaw("id, invoice_number, supplier_reference, total_amount, notes, {$invoiceDateExpr} AS doc_date, COALESCE(approved_at, created_at) AS sort_ts")->get() as $invoice) {
            if (bccomp((string) $invoice->total_amount, '0', 4) === 0) {
                continue;
            }
            $entries[] = [
                'date' => (string) $invoice->doc_date,
                'sort_ts' => (string) ($invoice->sort_ts ?? $invoice->doc_date),
                'sort_rank' => 10,
                'type' => 'purchase_invoice',
                'reference' => (string) ($invoice->invoice_number ?: '#'.$invoice->id),
                'notes' => (string) ($invoice->notes ?: $invoice->supplier_reference ?: ''),
                'debit' => bcadd((string) $invoice->total_amount, '0', 4),
                'credit' => '0.0000',
            ];
        }

        $returnsQuery = PurchaseReturn::query()
            ->join('purchase_invoices', 'purchase_invoices.id', '=', 'purchase_returns.purchase_invoice_id')
            ->whereNull('purchase_invoices.deleted_at')
            ->where('purchase_returns.supplier_id', $supplier->id)
            ->where('purchase_returns.status', 'approved')
            ->where($invoiceCurrency);
        $this->applyDateWindow($returnsQuery, $returnDateExpr, $fromDate, $toDate);
        foreach ($returnsQuery->selectRaw("purchase_returns.id, purchase_returns.return_number, purchase_returns.total_amount, purchase_returns.notes, {$returnDateExpr} AS doc_date, COALESCE(purchase_returns.approved_at, purchase_returns.created_at) AS sort_ts")->get() as $ret) {
            if (bccomp((string) $ret->total_amount, '0', 4) === 0) {
                continue;
            }
            $entries[] = [
                'date' => (string) $ret->doc_date,
                'sort_ts' => (string) ($ret->sort_ts ?? $ret->doc_date),
                'sort_rank' => 20,
                'type' => 'purchase_return',
                'reference' => (string) ($ret->return_number ?: '#'.$ret->id),
                'notes' => (string) ($ret->notes ?? ''),
                'debit' => '0.0000',
                'credit' => bcadd((string) $ret->total_amount, '0', 4),
            ];
        }

        $paymentsQuery = SupplierPaymentAllocation::query()
            ->join('supplier_payments', 'supplier_payments.id', '=', 'supplier_payment_allocations.supplier_payment_id')
            ->where('supplier_payments.supplier_id', $supplier->id)
            ->where('supplier_payments.currency_code', $currencyCode)
            ->where('supplier_payments.status', 'approved');
        $this->applyDateWindow($paymentsQuery, $paymentDateExpr, $fromDate, $toDate);
        $paymentRows = $paymentsQuery
            ->selectRaw("supplier_payments.id, supplier_payments.reference, supplier_payments.notes, {$paymentDateExpr} AS doc_date, COALESCE(supplier_payments.approved_at, supplier_payments.created_at) AS sort_ts, SUM(supplier_payment_allocations.amount) AS allocated_total")
            ->groupBy('supplier_payments.id', 'supplier_payments.reference', 'supplier_payments.notes', 'supplier_payments.payment_date', 'supplier_payments.approved_at', 'supplier_payments.created_at')
            ->get();
        foreach ($paymentRows as $payment) {
            if (bccomp((string) $payment->allocated_total, '0', 4) === 0) {
                continue;
            }
            $entries[] = [
                'date' => (string) $payment->doc_date,
                'sort_ts' => (string) ($payment->sort_ts ?? $payment->doc_date),
                'sort_rank' => 30,
                'type' => 'supplier_payment',
                'reference' => (string) ($payment->reference ?: '#'.$payment->id),
                'notes' => (string) ($payment->notes ?? ''),
                'debit' => '0.0000',
                'credit' => bcadd((string) $payment->allocated_total, '0', 4),
            ];
        }

        $adjustmentsQuery = SupplierAccountAdjustment::query()
            ->where('supplier_id', $supplier->id)
            ->where('currency_code', $currencyCode)
            ->where('status', 'approved');
        $this->applyDateWindow($adjustmentsQuery, $adjustmentDateExpr, $fromDate, $toDate);
        foreach ($adjustmentsQuery->selectRaw("id, direction, reference, reason, amount, {$adjustmentDateExpr} AS doc_date, COALESCE(approved_at, created_at) AS sort_ts")->get() as $adj) {
            $amt = bcadd((string) $adj->amount, '0', 4);
            if (bccomp($amt, '0', 4) === 0) {
                continue;
            }
            $isDebit = $adj->direction === 'debit';
            $entries[] = [
                'date' => (string) $adj->doc_date,
                'sort_ts' => (string) ($adj->sort_ts ?? $adj->doc_date),
                'sort_rank' => 40,
                'type' => $isDebit ? 'adjustment_debit' : 'adjustment_credit',
                'reference' => (string) ($adj->reference ?: '#'.$adj->id),
                'notes' => (string) ($adj->reason ?? ''),
                'debit' => $isDebit ? $amt : '0.0000',
                'credit' => $isDebit ? '0.0000' : $amt,
            ];
        }

        return $this->buildStatementPayload(
            [
                'id' => (int) $supplier->id,
                'code' => (string) ($supplier->code ?? '#'.$supplier->id),
                'name_ar' => (string) ($supplier->name_ar ?: $supplier->name_en),
                'name_en' => (string) ($supplier->name_en ?? ''),
                'phone' => (string) ($supplier->phone ?? ''),
            ],
            $openingBalance,
            $entries
        );
    }

    /**
     * @return array<int, array{opening: string, period: string, last_date: ?string}>
     */
    private function groupedPeriodTotals(
        Builder $query,
        string $groupColumn,
        string $amountExpr,
        string $dateExpr,
        ?string $fromDate,
        ?string $toDate,
    ): array {
        [$periodSql, $periodBindings] = $this->periodCondition($dateExpr, $fromDate, $toDate);

        if ($fromDate !== null) {
            $openingSql = "SUM(CASE WHEN {$dateExpr} < ? THEN {$amountExpr} ELSE 0 END) AS opening_total";
            $openingBindings = [$fromDate];
        } else {
            $openingSql = '0 AS opening_total';
            $openingBindings = [];
        }

        $periodSelect = "SUM(CASE WHEN {$periodSql} THEN {$amountExpr} ELSE 0 END) AS period_total";

        $lastDateBindings = [];
        if ($toDate !== null) {
            $lastDateSelect = "MAX(CASE WHEN {$dateExpr} <= ? THEN {$dateExpr} ELSE NULL END) AS last_date";
            $lastDateBindings[] = $toDate;
        } else {
            $lastDateSelect = "MAX({$dateExpr}) AS last_date";
        }

        $rows = $query
            ->selectRaw("{$groupColumn} AS party_id")
            ->selectRaw($openingSql, $openingBindings)
            ->selectRaw($periodSelect, $periodBindings)
            ->selectRaw($lastDateSelect, $lastDateBindings)
            ->groupBy($groupColumn)
            ->get();

        $mapped = [];
        foreach ($rows as $row) {
            $mapped[(int) $row->party_id] = [
                'opening' => bcadd((string) ($row->opening_total ?? '0'), '0', 4),
                'period' => bcadd((string) ($row->period_total ?? '0'), '0', 4),
                'last_date' => $row->last_date !== null ? (string) $row->last_date : null,
            ];
        }

        return $mapped;
    }

    /**
     * @param  list<int|string>  $customerIds
     * @return array<int, array{opening_net: string, period_pos: string, period_neg: string, last_date: ?string}>
     */
    private function groupedCustomerAdjustments(
        array $customerIds,
        Builder $saleIdsSubquery,
        string $dateExpr,
        ?string $fromDate,
        ?string $toDate,
    ): array {
        [$periodSql, $periodBindings] = $this->periodCondition($dateExpr, $fromDate, $toDate);

        $openingSql = $fromDate !== null
            ? "SUM(CASE WHEN {$dateExpr} < ? THEN amount ELSE 0 END) AS opening_net"
            : '0 AS opening_net';
        $openingBindings = $fromDate !== null ? [$fromDate] : [];

        $lastDateSelect = $toDate !== null
            ? "MAX(CASE WHEN {$dateExpr} <= ? THEN {$dateExpr} ELSE NULL END) AS last_date"
            : "MAX({$dateExpr}) AS last_date";
        $lastDateBindings = $toDate !== null ? [$toDate] : [];

        $rows = CustomerAccountAdjustment::query()
            ->whereIn('customer_id', $customerIds)
            ->where('status', 'approved')
            ->where(fn (Builder $q) => $q->whereNull('sale_id')->orWhereIn('sale_id', $saleIdsSubquery))
            ->selectRaw('customer_id AS party_id')
            ->selectRaw($openingSql, $openingBindings)
            ->selectRaw("SUM(CASE WHEN ({$periodSql}) AND amount > 0 THEN amount ELSE 0 END) AS period_pos", $periodBindings)
            ->selectRaw("SUM(CASE WHEN ({$periodSql}) AND amount < 0 THEN ABS(amount) ELSE 0 END) AS period_neg", $periodBindings)
            ->selectRaw($lastDateSelect, $lastDateBindings)
            ->groupBy('customer_id')
            ->get();

        $mapped = [];
        foreach ($rows as $row) {
            $mapped[(int) $row->party_id] = [
                'opening_net' => bcadd((string) ($row->opening_net ?? '0'), '0', 4),
                'period_pos' => bcadd((string) ($row->period_pos ?? '0'), '0', 4),
                'period_neg' => bcadd((string) ($row->period_neg ?? '0'), '0', 4),
                'last_date' => $row->last_date !== null ? (string) $row->last_date : null,
            ];
        }

        return $mapped;
    }

    /**
     * @param  list<int|string>  $supplierIds
     * @return array<int, array{opening_debit: string, opening_credit: string, period_debit: string, period_credit: string, last_date: ?string}>
     */
    private function groupedSupplierAdjustments(
        array $supplierIds,
        string $currencyCode,
        string $dateExpr,
        ?string $fromDate,
        ?string $toDate,
    ): array {
        [$periodSql, $periodBindings] = $this->periodCondition($dateExpr, $fromDate, $toDate);

        $openingDebitSql = $fromDate !== null
            ? "SUM(CASE WHEN {$dateExpr} < ? AND direction = 'debit' THEN amount ELSE 0 END) AS opening_debit"
            : '0 AS opening_debit';
        $openingCreditSql = $fromDate !== null
            ? "SUM(CASE WHEN {$dateExpr} < ? AND direction = 'credit' THEN amount ELSE 0 END) AS opening_credit"
            : '0 AS opening_credit';
        $openingBindings = $fromDate !== null ? [$fromDate] : [];

        $lastDateSelect = $toDate !== null
            ? "MAX(CASE WHEN {$dateExpr} <= ? THEN {$dateExpr} ELSE NULL END) AS last_date"
            : "MAX({$dateExpr}) AS last_date";
        $lastDateBindings = $toDate !== null ? [$toDate] : [];

        $rows = SupplierAccountAdjustment::query()
            ->whereIn('supplier_id', $supplierIds)
            ->where('currency_code', $currencyCode)
            ->where('status', 'approved')
            ->selectRaw('supplier_id AS party_id')
            ->selectRaw($openingDebitSql, $openingBindings)
            ->selectRaw($openingCreditSql, $openingBindings)
            ->selectRaw("SUM(CASE WHEN ({$periodSql}) AND direction = 'debit' THEN amount ELSE 0 END) AS period_debit", $periodBindings)
            ->selectRaw("SUM(CASE WHEN ({$periodSql}) AND direction = 'credit' THEN amount ELSE 0 END) AS period_credit", $periodBindings)
            ->selectRaw($lastDateSelect, $lastDateBindings)
            ->groupBy('supplier_id')
            ->get();

        $mapped = [];
        foreach ($rows as $row) {
            $mapped[(int) $row->party_id] = [
                'opening_debit' => bcadd((string) ($row->opening_debit ?? '0'), '0', 4),
                'opening_credit' => bcadd((string) ($row->opening_credit ?? '0'), '0', 4),
                'period_debit' => bcadd((string) ($row->period_debit ?? '0'), '0', 4),
                'period_credit' => bcadd((string) ($row->period_credit ?? '0'), '0', 4),
                'last_date' => $row->last_date !== null ? (string) $row->last_date : null,
            ];
        }

        return $mapped;
    }

    /** @return array{0: string, 1: list<string>} */
    private function periodCondition(string $dateExpr, ?string $fromDate, ?string $toDate): array
    {
        $parts = [];
        $bindings = [];

        if ($fromDate !== null) {
            $parts[] = "{$dateExpr} >= ?";
            $bindings[] = $fromDate;
        }
        if ($toDate !== null) {
            $parts[] = "{$dateExpr} <= ?";
            $bindings[] = $toDate;
        }

        return [$parts === [] ? '1 = 1' : implode(' AND ', $parts), $bindings];
    }

    private function applyDateWindow(Builder $query, string $dateExpr, ?string $fromDate, ?string $toDate): void
    {
        if ($fromDate !== null) {
            $query->whereRaw("{$dateExpr} >= ?", [$fromDate]);
        }
        if ($toDate !== null) {
            $query->whereRaw("{$dateExpr} <= ?", [$toDate]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $allRows
     * @return array{summary: array<string, mixed>, filtered_totals: array<string, string>, rows: list<array<string, mixed>>}
     */
    private function finalizeReport(array $allRows, string $search, string $balanceFilter): array
    {
        $totalDebt = '0.0000';
        $totalCredit = '0.0000';
        $openingTotal = '0.0000';
        $periodCharges = '0.0000';
        $periodPayments = '0.0000';
        $indebtedCount = 0;
        $creditCount = 0;

        foreach ($allRows as $row) {
            $openingTotal = bcadd($openingTotal, $row['opening_balance'], 4);
            $periodCharges = bcadd($periodCharges, $row['period_charges'], 4);
            $periodPayments = bcadd($periodPayments, $row['period_payments'], 4);

            $endingCmp = bccomp($row['ending_balance'], '0', 4);
            if ($endingCmp > 0) {
                $totalDebt = bcadd($totalDebt, $row['ending_balance'], 4);
                $indebtedCount++;
            } elseif ($endingCmp < 0) {
                $totalCredit = bcadd($totalCredit, ltrim($row['ending_balance'], '-'), 4);
                $creditCount++;
            }
        }

        $needle = mb_strtolower(trim($search));
        $filtered = array_values(array_filter($allRows, function (array $row) use ($needle, $balanceFilter): bool {
            if ($needle !== '') {
                $haystack = mb_strtolower(implode(' ', [
                    $row['name_ar'],
                    $row['name_en'],
                    $row['code'],
                    $row['phone'],
                ]));
                if (! str_contains($haystack, $needle)) {
                    return false;
                }
            }

            $endingCmp = bccomp($row['ending_balance'], '0', 4);

            return match ($balanceFilter) {
                'indebted' => $endingCmp > 0,
                'credit' => $endingCmp < 0,
                'nonzero' => $endingCmp !== 0,
                'active_in_period' => bccomp($row['period_charges'], '0', 4) > 0
                    || bccomp($row['period_payments'], '0', 4) > 0
                    || $endingCmp > 0,
                default => true,
            };
        }));

        usort($filtered, static function (array $a, array $b): int {
            $cmp = bccomp($b['ending_balance'], $a['ending_balance'], 4);
            if ($cmp !== 0) {
                return $cmp;
            }
            $chargesCmp = bccomp($b['period_charges'], $a['period_charges'], 4);
            if ($chargesCmp !== 0) {
                return $chargesCmp;
            }

            return strcmp($a['name_ar'], $b['name_ar']);
        });

        $fOpening = '0.0000';
        $fCharges = '0.0000';
        $fPayments = '0.0000';
        $fEnding = '0.0000';
        foreach ($filtered as $row) {
            $fOpening = bcadd($fOpening, $row['opening_balance'], 4);
            $fCharges = bcadd($fCharges, $row['period_charges'], 4);
            $fPayments = bcadd($fPayments, $row['period_payments'], 4);
            $fEnding = bcadd($fEnding, $row['ending_balance'], 4);
        }

        return [
            'summary' => [
                'total_debt' => $totalDebt,
                'indebted_count' => $indebtedCount,
                'total_credit' => $totalCredit,
                'credit_count' => $creditCount,
                'opening_total' => $openingTotal,
                'period_charges' => $periodCharges,
                'period_payments' => $periodPayments,
                'period_net' => bcsub($periodCharges, $periodPayments, 4),
                'total_parties' => count($allRows),
            ],
            'filtered_totals' => [
                'opening_balance' => $fOpening,
                'period_charges' => $fCharges,
                'period_payments' => $fPayments,
                'ending_balance' => $fEnding,
            ],
            'rows' => $filtered,
        ];
    }

    /**
     * @param  array<string, mixed>  $party
     * @param  list<array<string, mixed>>  $entries
     * @return array{
     *     party: array<string, mixed>,
     *     opening_balance: string,
     *     period_charges: string,
     *     period_payments: string,
     *     ending_balance: string,
     *     entries: list<array<string, mixed>>,
     *     truncated_count: int
     * }
     */
    private function buildStatementPayload(array $party, string $openingBalance, array $entries): array
    {
        usort($entries, static function (array $a, array $b): int {
            $d = strcmp($a['date'], $b['date']);
            if ($d !== 0) {
                return $d;
            }
            $ts = strcmp($a['sort_ts'], $b['sort_ts']);
            if ($ts !== 0) {
                return $ts;
            }

            return $a['sort_rank'] <=> $b['sort_rank'];
        });

        $running = bcadd($openingBalance, '0', 4);
        $periodCharges = '0.0000';
        $periodPayments = '0.0000';

        foreach ($entries as &$entry) {
            $periodCharges = bcadd($periodCharges, $entry['debit'], 4);
            $periodPayments = bcadd($periodPayments, $entry['credit'], 4);
            $running = bcsub(bcadd($running, $entry['debit'], 4), $entry['credit'], 4);
            $entry['running_balance'] = $running;
        }
        unset($entry);

        $truncatedCount = 0;
        $maxEntries = 250;
        if (count($entries) > $maxEntries) {
            $truncatedCount = count($entries) - $maxEntries;
            $entries = array_slice($entries, -$maxEntries);
        }

        return [
            'party' => $party,
            'opening_balance' => $openingBalance,
            'period_charges' => $periodCharges,
            'period_payments' => $periodPayments,
            'ending_balance' => $running,
            'entries' => $entries,
            'truncated_count' => $truncatedCount,
        ];
    }

    /** @return array{summary: array<string, mixed>, filtered_totals: array<string, string>, rows: list<array<string, mixed>>} */
    private function emptyReport(): array
    {
        return [
            'summary' => [
                'total_debt' => '0.0000',
                'indebted_count' => 0,
                'total_credit' => '0.0000',
                'credit_count' => 0,
                'opening_total' => '0.0000',
                'period_charges' => '0.0000',
                'period_payments' => '0.0000',
                'period_net' => '0.0000',
                'total_parties' => 0,
            ],
            'filtered_totals' => [
                'opening_balance' => '0.0000',
                'period_charges' => '0.0000',
                'period_payments' => '0.0000',
                'ending_balance' => '0.0000',
            ],
            'rows' => [],
        ];
    }

    private function invoiceCurrencyClosure(string $currencyCode, string $table): \Closure
    {
        return static fn (Builder $query) => $query
            ->where("{$table}.currency_code", $currencyCode)
            ->when($currencyCode === 'EGP', fn (Builder $currency) => $currency->orWhereNull("{$table}.currency_code"));
    }

    private function normalizeCurrency(string $currencyCode): string
    {
        $currencyCode = strtoupper(trim($currencyCode));
        if (! preg_match('/^[A-Z]{3}$/', $currencyCode)) {
            throw new InvalidArgumentException(__('Currency code must contain three letters.'));
        }

        return $currencyCode;
    }

    /** @return array{0: ?string, 1: ?string} */
    private function normalizeDateRange(?string $fromDate, ?string $toDate): array
    {
        $from = trim((string) $fromDate);
        $to = trim((string) $toDate);
        $from = $from !== '' ? $from : null;
        $to = $to !== '' ? $to : null;

        if ($from !== null && $to !== null && $from > $to) {
            return [$to, $from];
        }

        return [$from, $to];
    }

    /** @param  list<?string>  $dates */
    private function maxDate(array $dates): ?string
    {
        $max = null;
        foreach ($dates as $date) {
            if ($date !== null && $date !== '' && ($max === null || $date > $max)) {
                $max = $date;
            }
        }

        return $max;
    }
}
