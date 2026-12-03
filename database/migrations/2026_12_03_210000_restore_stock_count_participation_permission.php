<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        DB::table('permissions')->insertOrIgnore([
            'code' => 'stock_counts.participate',
            'module' => 'stock_counts',
            'action' => 'participate',
            'sensitivity' => 'normal',
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        // This permission predates the repair and may already have role grants.
    }
};
