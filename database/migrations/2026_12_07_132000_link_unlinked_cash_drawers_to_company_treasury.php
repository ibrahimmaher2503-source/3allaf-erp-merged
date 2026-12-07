<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $unlinkedCompanyIds = DB::table('cash_drawers')
            ->whereNull('treasury_cash_account_id')
            ->distinct()
            ->pluck('company_id');

        if ($unlinkedCompanyIds->isEmpty()) {
            return;
        }

        $now = now();

        foreach ($unlinkedCompanyIds as $companyId) {
            if ($companyId === null) {
                continue;
            }

            $currency = strtoupper(trim((string) DB::table('companies')->where('id', $companyId)->value('currency_code')));
            if (preg_match('/^[A-Z]{3}$/', $currency) !== 1 || $currency === 'TBD') {
                continue;
            }

            $accountId = DB::table('cash_accounts')
                ->where('company_id', $companyId)
                ->where('type', 'cash')
                ->where('status', 'active')
                ->whereRaw('UPPER(currency_code) = ?', [$currency])
                ->orderBy('id')
                ->value('id');

            if ($accountId === null) {
                $baseCode = DB::table('cash_accounts')
                    ->where('company_id', $companyId)
                    ->where('code', 'TR-MAIN')
                    ->exists()
                    ? 'CASH-MAIN-'.$companyId
                    : 'TR-MAIN';

                $code = $baseCode;
                $suffix = 1;
                while (DB::table('cash_accounts')->where('company_id', $companyId)->where('code', $code)->exists()) {
                    $suffix++;
                    $code = $baseCode.'-'.$suffix;
                }

                $accountId = DB::table('cash_accounts')->insertGetId([
                    'company_id' => $companyId,
                    'code' => $code,
                    'name_ar' => 'الخزنة الرئيسية',
                    'name_en' => 'Main Cash Treasury',
                    'type' => 'cash',
                    'currency_code' => $currency,
                    'status' => 'active',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            DB::table('cash_drawers')
                ->where('company_id', $companyId)
                ->whereNull('treasury_cash_account_id')
                ->update([
                    'treasury_cash_account_id' => $accountId,
                    'updated_at' => $now,
                ]);
        }
    }

    public function down(): void
    {
        // Preserves linked treasury accounts and any shift transfer history.
    }
};
