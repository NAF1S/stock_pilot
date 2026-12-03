<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Seller-owned supply catalog: profiles, offers, and confirmed buyer mappings.
 *
 * State columns are strings, not SQL enums: the marketplace lifecycle will grow
 * (dispute, return, partial states) and an enum change is a table rewrite on
 * MySQL. Closed sets are enforced by model constants plus validation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sp_supplier_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->unique()->constrained('sp_organizations');
            $table->string('display_name')->nullable();
            $table->string('tagline', 160)->nullable();
            $table->text('about')->nullable();
            $table->string('logo_url')->nullable();
            $table->string('logo_asset_path')->nullable();
            $table->json('service_regions')->nullable();
            $table->string('fulfillment_policy', 2000)->nullable();
            $table->string('state', 16)->default('draft');   // draft|published|paused
            $table->boolean('whatsapp_public_override')->nullable();
            $table->decimal('rating_average', 4, 2)->nullable();
            $table->unsignedInteger('rating_count')->default(0);
            $table->decimal('on_time_rate', 6, 4)->nullable();
            $table->decimal('fill_rate', 6, 4)->nullable();
            $table->unsignedInteger('completed_order_count')->default(0);
            $table->timestamp('metrics_refreshed_at')->nullable();
            $table->timestamps();

            $table->index(['state', 'rating_average']);
        });

        Schema::create('sp_supply_offers', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('seller_organization_id')->constrained('sp_organizations');
            $table->string('source_type', 16);                     // product|item
            $table->unsignedBigInteger('source_id');
            $table->string('title');
            $table->text('description')->nullable();
            // Resolved public image (may be the seller's original URL) plus the
            // portal-hosted copy so another tenant's browser never has to reach
            // the seller's WordPress host.
            $table->string('image_url', 2048)->nullable();
            $table->string('image_asset_path')->nullable();
            $table->string('image_state', 16)->default('none');   // none|pending|ready|degraded
            $table->timestamp('image_updated_at')->nullable();
            $table->string('unit', 32)->default('pcs');
            $table->char('currency', 3)->default('BDT');
            $table->decimal('unit_price', 14, 4);
            $table->decimal('min_order_qty', 14, 4)->default(1);
            $table->decimal('order_multiple', 14, 4)->default(1);
            $table->decimal('max_order_qty', 14, 4)->nullable();
            $table->unsignedInteger('lead_time_days')->default(0);
            $table->decimal('shipping_charge', 14, 4)->default(0);
            $table->string('shipping_note', 255)->nullable();
            $table->json('service_regions')->nullable();
            // How much of the seller's private balance another tenant may see.
            $table->string('availability_visibility', 16)->default('hidden'); // hidden|in_stock|range|exact
            $table->decimal('availability_cap', 14, 4)->nullable();
            $table->string('state', 16)->default('draft');        // draft|published|paused|archived
            $table->timestamp('published_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('sp_users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['seller_organization_id', 'source_type', 'source_id'], 'sp_offers_source_unique');
            $table->index(['state', 'seller_organization_id']);
            $table->index(['title']);
            $table->index(['currency', 'unit_price']);
        });

        Schema::create('sp_supply_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('buyer_organization_id')->constrained('sp_organizations');
            $table->foreignId('offer_id')->constrained('sp_supply_offers')->cascadeOnDelete();
            $table->string('target_type', 16);                    // product|item
            $table->unsignedBigInteger('target_id');
            // Buyer units per one seller unit: receive 1 seller unit => N buyer units.
            $table->decimal('conversion_ratio', 14, 4)->default(1);
            $table->foreignId('confirmed_by')->nullable()->constrained('sp_users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();

            $table->unique(['buyer_organization_id', 'offer_id'], 'sp_mapping_buyer_offer_unique');
            $table->index(['buyer_organization_id', 'target_type', 'target_id'], 'sp_mapping_target_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sp_supply_mappings');
        Schema::dropIfExists('sp_supply_offers');
        Schema::dropIfExists('sp_supplier_profiles');
    }
};
