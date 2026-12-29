<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('sale_payments', 'cash_account_id')) {
            Schema::table('sale_payments', function (Blueprint $table): void {
                $table->foreignId('cash_account_id')
                    ->nullable()
                    ->after('gift_card_id')
                    ->constrained('cash_accounts')
                    ->restrictOnDelete();
                $table->index('cash_account_id', 'sale_payments_cash_account_id_index');
            });
        }

        if (! Schema::hasColumn('pos_open_order_payments', 'cash_account_id')) {
            Schema::table('pos_open_order_payments', function (Blueprint $table): void {
                $table->foreignId('cash_account_id')
                    ->nullable()
                    ->after('payment_method_id')
                    ->constrained('cash_accounts')
                    ->nullOnDelete();
            });
        }

        $now = now();
        $defaults = [
            [
                'code' => 'BANK_TRANSFER',
                'name_ar' => 'حساب بنكي',
                'name_en' => 'Bank account',
                'type' => 'transfer',
                'requires_evidence' => false,
                'offline_eligible' => false,
                'status' => 'active',
                'policy_notes' => 'Posts directly to the selected active bank treasury account.',
            ],
            [
                'code' => 'WALLET',
                'name_ar' => 'محفظة إلكترونية',
                'name_en' => 'Electronic wallet',
                'type' => 'manual_electronic',
                'requires_evidence' => false,
                'offline_eligible' => false,
                'status' => 'active',
                'policy_notes' => 'Posts directly to the selected active electronic wallet treasury account.',
            ],
        ];

        foreach ($defaults as $method) {
            $exists = DB::table('payment_methods')
                ->where('code', $method['code'])
                ->orWhere(function ($query) use ($method): void {
                    $query->where('type', $method['type'])->where('status', 'active');
                })
                ->exists();

            if (! $exists) {
                DB::table('payment_methods')->insert($method + [
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('pos_open_order_payments', 'cash_account_id')) {
            Schema::table('pos_open_order_payments', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('cash_account_id');
            });
        }

        if (Schema::hasColumn('sale_payments', 'cash_account_id')) {
            Schema::table('sale_payments', function (Blueprint $table): void {
                $table->dropIndex('sale_payments_cash_account_id_index');
                $table->dropConstrainedForeignId('cash_account_id');
            });
        }
    }
};
