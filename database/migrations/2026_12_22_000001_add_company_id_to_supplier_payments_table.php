<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('supplier_payments', 'company_id')) {
            Schema::table('supplier_payments', function (Blueprint $table): void {
                $table->foreignId('company_id')
                    ->nullable()
                    ->after('supplier_id')
                    ->constrained('companies')
                    ->restrictOnDelete();
                $table->index(['company_id', 'supplier_id', 'status', 'payment_date'], 'supplier_payments_company_balance_idx');
            });
        }

        // 1. Backfill from historical invoice allocations (oldest path of truth)
        $fromAllocations = DB::table('supplier_payment_allocations')
            ->join('purchase_invoices', 'purchase_invoices.id', '=', 'supplier_payment_allocations.purchase_invoice_id')
            ->join('stores', 'stores.id', '=', 'purchase_invoices.store_id')
            ->whereNotNull('stores.company_id')
            ->select('supplier_payment_allocations.supplier_payment_id', 'stores.company_id')
            ->get()
            ->groupBy('supplier_payment_id');

        foreach ($fromAllocations as $paymentId => $rows) {
            $companyId = $rows->first()?->company_id;
            if ($companyId !== null) {
                DB::table('supplier_payments')
                    ->where('id', $paymentId)
                    ->whereNull('company_id')
                    ->update(['company_id' => $companyId]);
            }
        }

        // 2. Backfill from cash_account_id
        $fromCashAccounts = DB::table('supplier_payments')
            ->join('cash_accounts', 'cash_accounts.id', '=', 'supplier_payments.cash_account_id')
            ->whereNull('supplier_payments.company_id')
            ->whereNotNull('cash_accounts.company_id')
            ->select('supplier_payments.id', 'cash_accounts.company_id')
            ->get();

        foreach ($fromCashAccounts as $row) {
            DB::table('supplier_payments')
                ->where('id', $row->id)
                ->whereNull('company_id')
                ->update(['company_id' => $row->company_id]);
        }

        // 3. Backfill from shift_id -> stores.company_id
        $fromShifts = DB::table('supplier_payments')
            ->join('pos_shifts', 'pos_shifts.id', '=', 'supplier_payments.shift_id')
            ->join('stores', 'stores.id', '=', 'pos_shifts.store_id')
            ->whereNull('supplier_payments.company_id')
            ->whereNotNull('stores.company_id')
            ->select('supplier_payments.id', 'stores.company_id')
            ->get();

        foreach ($fromShifts as $row) {
            DB::table('supplier_payments')
                ->where('id', $row->id)
                ->whereNull('company_id')
                ->update(['company_id' => $row->company_id]);
        }

        // 4. Fallback: single active company
        $activeCompanies = DB::table('companies')->where('status', 'active')->pluck('id');
        if ($activeCompanies->count() === 1) {
            DB::table('supplier_payments')
                ->whereNull('company_id')
                ->update(['company_id' => $activeCompanies->first()]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('supplier_payments', 'company_id')) {
            Schema::table('supplier_payments', function (Blueprint $table): void {
                $table->dropIndex('supplier_payments_company_balance_idx');
                $table->dropConstrainedForeignId('company_id');
            });
        }
    }
};
