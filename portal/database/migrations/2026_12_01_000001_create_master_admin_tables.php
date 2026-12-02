<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sp_master_admins')) {
            Schema::create('sp_master_admins', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->string('email')->unique();
                $table->string('password');
                $table->boolean('is_active')->default(true);
                $table->timestamp('last_login_at')->nullable();
                $table->rememberToken();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('sp_master_login_challenges')) {
            Schema::create('sp_master_login_challenges', function (Blueprint $table) {
                $table->id();
                $table->foreignId('master_admin_id')->constrained('sp_master_admins')->cascadeOnDelete();
                $table->string('code_hash');
                $table->timestamp('expires_at');
                $table->timestamp('consumed_at')->nullable();
                $table->unsignedTinyInteger('attempts')->default(0);
                $table->string('ip', 45)->nullable();
                $table->string('user_agent')->nullable();
                $table->timestamps();

                $table->index(['master_admin_id', 'expires_at']);
            });
        }

        if (! Schema::hasTable('sp_master_activity')) {
            Schema::create('sp_master_activity', function (Blueprint $table) {
                $table->id();
                $table->foreignId('master_admin_id')->nullable()->constrained('sp_master_admins')->nullOnDelete();
                $table->foreignId('organization_id')->nullable()->constrained('sp_organizations')->nullOnDelete();
                $table->string('action');
                $table->json('before')->nullable();
                $table->json('after')->nullable();
                $table->string('ip', 45)->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->index(['organization_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sp_master_activity');
        Schema::dropIfExists('sp_master_login_challenges');
        Schema::dropIfExists('sp_master_admins');
    }
};
