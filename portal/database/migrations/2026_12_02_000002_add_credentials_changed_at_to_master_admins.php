<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('sp_master_admins', 'credentials_changed_at')) {
            Schema::table('sp_master_admins', function (Blueprint $table) {
                // Any master session whose 2FA stamp predates this value is
                // dead. This is what makes a password reset revoke sessions on
                // EVERY session driver, not just the database one.
                $table->timestamp('credentials_changed_at')->nullable()->after('last_login_at');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('sp_master_admins', 'credentials_changed_at')) {
            Schema::table('sp_master_admins', function (Blueprint $table) {
                $table->dropColumn('credentials_changed_at');
            });
        }
    }
};
