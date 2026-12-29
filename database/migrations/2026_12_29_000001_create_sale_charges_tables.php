<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sale_charges', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sale_id')->constrained('sales')->cascadeOnDelete();
            $table->string('charge_type', 30);
            $table->decimal('amount', 14, 2);
            $table->string('notes', 255)->nullable();
            $table->timestamps();
            $table->index(['sale_id', 'charge_type']);
        });

        Schema::create('pos_open_order_charges', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('pos_open_order_id')->constrained('pos_open_orders')->cascadeOnDelete();
            $table->unsignedInteger('line_position');
            $table->string('charge_type', 30);
            $table->decimal('amount', 14, 2);
            $table->string('notes', 255)->nullable();
            $table->timestamps();
            $table->unique(['pos_open_order_id', 'line_position'], 'pos_open_order_charge_position_unique');
        });

        if (! Schema::hasColumn('sales', 'charges_total')) {
            Schema::table('sales', function (Blueprint $table): void {
                $table->decimal('charges_total', 14, 2)->default(0)->after('tax_total');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('sales', 'charges_total')) {
            Schema::table('sales', function (Blueprint $table): void {
                $table->dropColumn('charges_total');
            });
        }
        Schema::dropIfExists('pos_open_order_charges');
        Schema::dropIfExists('sale_charges');
    }
};
