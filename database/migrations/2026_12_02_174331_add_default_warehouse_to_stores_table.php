<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table): void {
            // NULL leaves ordinary stores unmarked; only one row can hold true.
            $table->boolean('is_default_warehouse')->nullable()->unique('stores_default_warehouse_unique');
        });
    }

    public function down(): void
    {
        Schema::table('stores', function (Blueprint $table): void {
            $table->dropUnique('stores_default_warehouse_unique');
            $table->dropColumn('is_default_warehouse');
        });
    }
};
