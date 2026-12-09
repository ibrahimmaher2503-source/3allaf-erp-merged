<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('product_quantity_price_rules')) {
            return;
        }

        Schema::create('product_quantity_price_rules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->decimal('min_quantity', 14, 6);
            $table->foreignId('price_list_id')->constrained('price_lists')->restrictOnDelete();
            $table->string('status', 20)->default('active');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'product_id', 'min_quantity'], 'pqpr_company_product_min_qty_unique');
            $table->index(['company_id', 'product_id', 'status'], 'pqpr_company_product_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_quantity_price_rules');
    }
};
