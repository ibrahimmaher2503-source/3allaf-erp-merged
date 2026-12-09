<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $productIds = DB::table('product_units')
            ->join('units', 'units.id', '=', 'product_units.unit_id')
            ->where('product_units.is_base_unit', true)
            ->where('units.decimal_places', '>', 0)
            ->distinct()
            ->pluck('product_units.product_id')
            ->all();

        if ($productIds !== []) {
            DB::table('products')
                ->whereIn('id', $productIds)
                ->where('fractional_quantity', false)
                ->update(['fractional_quantity' => true]);
        }

        DB::table('products')
            ->where('fractional_quantity', false)
            ->whereIn(DB::raw("LOWER(COALESCE(unit_of_measure, ''))"), ['kg', 'g', 'bag', 'ton', 'liter', 'l'])
            ->update(['fractional_quantity' => true]);
    }

    public function down(): void
    {
        // Non-destructive data backfill; intentionally kept on rollback.
    }
};
