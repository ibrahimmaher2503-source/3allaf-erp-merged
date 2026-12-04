<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_groups', function (Blueprint $table): void {
            $table->foreignId('price_list_id')
                ->nullable()
                ->after('parent_id')
                ->constrained('price_lists')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('customer_groups', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('price_list_id');
        });
    }
};
