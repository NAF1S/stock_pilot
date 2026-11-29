<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('sp_items', 'is_discontinued')) {
            Schema::table('sp_items', function (Blueprint $table) {
                $table->boolean('is_discontinued')->default(false)->after('is_active');
            });
        }

        if (! Schema::hasColumn('sp_products', 'is_discontinued')) {
            Schema::table('sp_products', function (Blueprint $table) {
                $table->boolean('is_discontinued')->default(false)->after('is_active');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('sp_items', 'is_discontinued')) {
            Schema::table('sp_items', function (Blueprint $table) {
                $table->dropColumn('is_discontinued');
            });
        }

        if (Schema::hasColumn('sp_products', 'is_discontinued')) {
            Schema::table('sp_products', function (Blueprint $table) {
                $table->dropColumn('is_discontinued');
            });
        }
    }
};
