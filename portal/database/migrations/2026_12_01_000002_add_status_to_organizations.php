<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('sp_organizations', 'status')) {
            Schema::table('sp_organizations', function (Blueprint $table) {
                $table->string('status', 20)->default('pending')->after('name');
                $table->string('status_reason')->nullable()->after('status');
                $table->timestamp('status_changed_at')->nullable()->after('status_reason');
                $table->timestamp('approved_at')->nullable()->after('status_changed_at');
                $table->timestamp('cancelled_at')->nullable()->after('approved_at');

                $table->index('status');
            });
        }

        // Organizations that existed before master approval did are already in
        // production. Leaving them "pending" would lock out every live tenant.
        DB::table('sp_organizations')
            ->where('status', 'pending')
            ->whereNull('approved_at')
            ->update([
                'status' => 'active',
                'approved_at' => now(),
                'status_changed_at' => now(),
            ]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('sp_organizations', 'status')) {
            Schema::table('sp_organizations', function (Blueprint $table) {
                $table->dropIndex(['status']);
                $table->dropColumn(['status', 'status_reason', 'status_changed_at', 'approved_at', 'cancelled_at']);
            });
        }
    }
};
