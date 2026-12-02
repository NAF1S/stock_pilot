<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('sp_master_login_challenges', 'purpose')) {
            Schema::table('sp_master_login_challenges', function (Blueprint $table) {
                // 'login' | 'reset'. Kept apart so a sign-in code can never be
                // replayed against the password-reset endpoint, and vice versa.
                $table->string('purpose', 20)->default('login')->after('master_admin_id');

                $table->index(['master_admin_id', 'purpose']);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('sp_master_login_challenges', 'purpose')) {
            Schema::table('sp_master_login_challenges', function (Blueprint $table) {
                $table->dropIndex(['master_admin_id', 'purpose']);
                $table->dropColumn('purpose');
            });
        }
    }
};
