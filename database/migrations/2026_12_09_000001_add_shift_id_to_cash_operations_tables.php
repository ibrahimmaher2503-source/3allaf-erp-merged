<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('customer_receipts', 'shift_id')) {
            Schema::table('customer_receipts', function (Blueprint $table): void {
                $table->foreignId('shift_id')->nullable()->after('cash_account_id')->constrained('pos_shifts')->nullOnDelete();
            });
        }

        if (! Schema::hasColumn('supplier_payments', 'shift_id')) {
            Schema::table('supplier_payments', function (Blueprint $table): void {
                $table->foreignId('shift_id')->nullable()->after('cash_account_id')->constrained('pos_shifts')->nullOnDelete();
            });
        }

        if (! Schema::hasColumn('expenses', 'shift_id')) {
            Schema::table('expenses', function (Blueprint $table): void {
                $table->foreignId('shift_id')->nullable()->after('cash_account_id')->constrained('pos_shifts')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('expenses', 'shift_id')) {
            Schema::table('expenses', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('shift_id');
            });
        }

        if (Schema::hasColumn('supplier_payments', 'shift_id')) {
            Schema::table('supplier_payments', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('shift_id');
            });
        }

        if (Schema::hasColumn('customer_receipts', 'shift_id')) {
            Schema::table('customer_receipts', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('shift_id');
            });
        }
    }
};
