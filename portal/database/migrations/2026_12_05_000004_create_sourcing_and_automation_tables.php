<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Derived sourcing plans, guarded replenishment automation, and the audit/outbox
 * spine. Everything here is either a planning snapshot or an event trail — none
 * of it writes stock.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sp_sourcing_needs', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('organization_id')->constrained('sp_organizations');
            $table->string('entity_type', 16);
            $table->unsignedBigInteger('entity_id');
            $table->decimal('effective_available', 14, 4);
            $table->decimal('daily_demand', 14, 4)->nullable();
            $table->decimal('horizon_demand', 14, 4)->nullable();
            $table->decimal('safety_buffer', 14, 4)->default(0);
            $table->decimal('inbound_qty', 14, 4)->default(0);
            $table->decimal('required_qty', 14, 4)->default(0);
            $table->date('projected_stockout_on')->nullable();
            $table->date('order_by_date')->nullable();
            $table->string('risk_level', 16)->nullable();
            $table->char('currency', 3)->default('BDT');
            $table->decimal('budget_cap', 14, 4)->nullable();
            $table->unsignedInteger('lead_time_days')->default(0);
            $table->unsignedInteger('review_period_days')->default(0);
            $table->unsignedInteger('cover_days')->default(30);
            $table->decimal('service_level', 4, 3)->default(0.95);
            $table->string('forecast_model', 64)->nullable();
            $table->timestamp('forecast_generated_at')->nullable();
            $table->string('confidence', 16)->default('unknown');  // high|medium|low|unknown
            $table->json('inputs')->nullable();
            $table->string('algorithm_version', 32)->default('plan-v1');
            $table->timestamp('computed_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'entity_type', 'entity_id'], 'sp_sourcing_need_target_unique');
            $table->index(['organization_id', 'risk_level']);
        });

        Schema::create('sp_sourcing_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sourcing_need_id')->constrained('sp_sourcing_needs')->cascadeOnDelete();
            $table->foreignId('offer_id')->constrained('sp_supply_offers')->cascadeOnDelete();
            $table->decimal('quantity', 14, 4);
            $table->decimal('unit_price', 14, 4);
            $table->decimal('shipping', 14, 4)->default(0);
            $table->decimal('landed_total', 14, 4)->default(0);
            $table->date('expected_arrival_on')->nullable();
            $table->boolean('arrives_in_time')->default(true);
            $table->boolean('eligible')->default(true);
            $table->json('rejection_reasons')->nullable();
            $table->decimal('score', 8, 4)->nullable();
            $table->unsignedInteger('rank')->nullable();
            $table->json('score_components')->nullable();
            $table->json('input_snapshot')->nullable();
            $table->timestamps();

            $table->unique(['sourcing_need_id', 'offer_id'], 'sp_sourcing_option_unique');
            $table->index(['sourcing_need_id', 'rank']);
        });

        Schema::create('sp_replenishment_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('sp_organizations');
            $table->string('entity_type', 16);
            $table->unsignedBigInteger('entity_id');
            $table->string('mode', 16)->default('suggest');        // off|suggest|auto
            $table->json('supplier_ids')->nullable();               // ordered priority list
            $table->boolean('allow_fallback_supplier')->default(false);
            $table->unsignedInteger('cover_days')->default(30);
            $table->unsignedInteger('review_period_days')->default(7);
            $table->decimal('service_level', 4, 3)->default(0.95);
            $table->unsignedInteger('max_lead_time_days')->nullable();
            $table->decimal('max_unit_price', 14, 4)->nullable();
            $table->decimal('max_order_qty', 14, 4)->nullable();
            $table->decimal('max_order_budget', 14, 4)->nullable();
            $table->decimal('max_rolling_spend', 14, 4)->nullable();
            $table->unsignedInteger('rolling_spend_days')->default(30);
            $table->unsignedInteger('min_hours_between_requests')->default(24);
            $table->unsignedInteger('forecast_max_age_hours')->default(72);
            $table->boolean('require_fresh_forecast')->default(true);
            $table->boolean('paused')->default(false);
            $table->timestamp('last_run_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('sp_users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'entity_type', 'entity_id'], 'sp_replenishment_target_unique');
        });

        Schema::create('sp_replenishment_runs', function (Blueprint $table) {
            $table->id();
            $table->string('trigger_key', 96)->unique();
            $table->foreignId('rule_id')->constrained('sp_replenishment_rules')->cascadeOnDelete();
            $table->foreignId('sourcing_need_id')->nullable()->constrained('sp_sourcing_needs')->nullOnDelete();
            $table->string('outcome', 16);                         // sent|draft|blocked|skipped|preview
            $table->json('reason_codes')->nullable();
            $table->json('input_snapshot')->nullable();
            $table->uuid('supply_order_public_id')->nullable();
            $table->string('actor', 16)->default('automation');
            $table->timestamps();

            $table->index(['rule_id', 'created_at']);
        });

        Schema::create('sp_supply_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supply_order_id')->nullable()->constrained('sp_supply_orders')->cascadeOnDelete();
            $table->foreignId('offer_id')->nullable()->constrained('sp_supply_offers')->nullOnDelete();
            $table->foreignId('acting_organization_id')->nullable()->constrained('sp_organizations')->nullOnDelete();
            $table->foreignId('counterparty_organization_id')->nullable()->constrained('sp_organizations')->nullOnDelete();
            $table->foreignId('actor_user_id')->nullable()->constrained('sp_users')->nullOnDelete();
            $table->string('actor_kind', 16)->default('user');      // user|automation|system
            $table->string('action', 40);
            $table->string('state_from', 24)->nullable();
            $table->string('state_to', 24)->nullable();
            $table->string('idempotency_key', 96)->nullable();
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->timestamp('occurred_at')->useCurrent();

            $table->index(['supply_order_id', 'occurred_at']);
            $table->index(['acting_organization_id', 'occurred_at']);
            $table->index(['action', 'occurred_at']);
        });

        Schema::create('sp_supply_outbox', function (Blueprint $table) {
            $table->id();
            $table->string('event_type', 64);
            $table->string('aggregate_type', 32);
            $table->string('aggregate_id', 64);
            $table->string('dedupe_key', 128)->unique();
            $table->json('payload')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('available_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamps();

            $table->index(['delivered_at', 'available_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sp_supply_outbox');
        Schema::dropIfExists('sp_supply_events');
        Schema::dropIfExists('sp_replenishment_runs');
        Schema::dropIfExists('sp_replenishment_rules');
        Schema::dropIfExists('sp_sourcing_options');
        Schema::dropIfExists('sp_sourcing_needs');
    }
};
