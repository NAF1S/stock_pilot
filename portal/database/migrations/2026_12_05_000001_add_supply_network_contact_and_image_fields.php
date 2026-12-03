<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Supply-network identity and contact fields.
 *
 * Additive only: existing installations keep working untouched. Every block is
 * guarded so a partially-applied run can be re-executed safely (MySQL commits
 * DDL immediately).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sp_organizations', function (Blueprint $table) {
            if (! Schema::hasColumn('sp_organizations', 'whatsapp_number')) {
                // Digits only, country code included, no leading "+" (wa.me form).
                $table->string('whatsapp_number', 20)->nullable()->after('low_stock_email');
            }

            if (! Schema::hasColumn('sp_organizations', 'whatsapp_visibility')) {
                $table->string('whatsapp_visibility', 16)->default('on_request')->after('whatsapp_number');
            }

            if (! Schema::hasColumn('sp_organizations', 'whatsapp_verified_at')) {
                $table->timestamp('whatsapp_verified_at')->nullable()->after('whatsapp_visibility');
            }

            if (! Schema::hasColumn('sp_organizations', 'is_qa')) {
                // QA tenants are excluded from discovery, ranking and business metrics,
                // and are the only organizations the purge command will delete.
                $table->boolean('is_qa')->default(false)->after('whatsapp_verified_at');
            }
        });

        Schema::table('sp_items', function (Blueprint $table) {
            if (! Schema::hasColumn('sp_items', 'image_url')) {
                $table->string('image_url')->nullable()->after('low_stock_threshold');
            }

            if (! Schema::hasColumn('sp_items', 'image_source')) {
                $table->string('image_source', 16)->default('none')->after('image_url');
            }

            if (! Schema::hasColumn('sp_items', 'image_synced_at')) {
                $table->timestamp('image_synced_at')->nullable()->after('image_source');
            }
        });

        Schema::table('sp_organizations', function (Blueprint $table) {
            if (Schema::hasColumn('sp_organizations', 'is_qa') && ! Schema::hasIndex('sp_organizations', 'sp_org_qa_idx')) {
                $table->index('is_qa', 'sp_org_qa_idx');
            }
        });
    }

    public function down(): void
    {
        Schema::table('sp_items', function (Blueprint $table) {
            foreach (['image_url', 'image_source', 'image_synced_at'] as $column) {
                if (Schema::hasColumn('sp_items', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::table('sp_organizations', function (Blueprint $table) {
            if (Schema::hasIndex('sp_organizations', 'sp_org_qa_idx')) {
                $table->dropIndex('sp_org_qa_idx');
            }

            foreach (['whatsapp_number', 'whatsapp_visibility', 'whatsapp_verified_at', 'is_qa'] as $column) {
                if (Schema::hasColumn('sp_organizations', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
