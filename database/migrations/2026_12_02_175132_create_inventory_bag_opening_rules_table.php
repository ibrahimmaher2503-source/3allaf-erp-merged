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
        Schema::create('inventory_bag_opening_rules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('bag_product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('loose_product_id')->constrained('products')->restrictOnDelete();
            $table->decimal('kilograms_per_bag', 12, 6);
            $table->timestamps();

            $table->unique(['company_id', 'bag_product_id'], 'bag_opening_rules_company_bag_unique');
        });

        Schema::table('inventory_adjustments', function (Blueprint $table): void {
            $table->foreignId('bag_opening_rule_id')->nullable()->constrained('inventory_bag_opening_rules')->restrictOnDelete();
        });

        DB::table('permissions')->insertOrIgnore([
            'code' => 'inventory_stock_card.open_bag',
            'module' => 'inventory_stock_card',
            'action' => 'open_bag',
            'sensitivity' => 'sensitive',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        if (DB::table('inventory_bag_opening_rules')->exists() || DB::table('inventory_adjustments')->whereNotNull('bag_opening_rule_id')->exists()) {
            throw new RuntimeException('Keep the bag opening schema to preserve configured rules and movement history.');
        }

        Schema::table('inventory_adjustments', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('bag_opening_rule_id');
        });

        Schema::dropIfExists('inventory_bag_opening_rules');

        DB::table('permissions')->where('code', 'inventory_stock_card.open_bag')
            ->whereNotIn('id', DB::table('role_permissions')->select('permission_id'))->delete();
    }
};
