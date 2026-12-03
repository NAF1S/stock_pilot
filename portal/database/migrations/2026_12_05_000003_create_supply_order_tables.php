<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The shared commercial aggregate: one order document moves from request
 * through negotiation, acceptance, reservation, shipment and receipt.
 *
 * Fulfillment, external payment and receipt are deliberately independent
 * columns. Collapsing them into one status is what makes real procurement
 * systems lie about what happened.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sp_supply_orders', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('reference', 32)->unique();
            $table->foreignId('buyer_organization_id')->constrained('sp_organizations');
            $table->foreignId('seller_organization_id')->constrained('sp_organizations');
            $table->string('origin', 16)->default('manual');       // manual|rule

            // Negotiation + fulfillment lifecycle.
            $table->string('state', 24)->default('requested');
            // null until payment is recorded; manual|pending|partial|paid|refunded
            $table->string('payment_state', 16)->default('unrecorded');
            $table->string('receipt_state', 16)->default('none');  // none|partial|complete

            $table->char('currency', 3);
            $table->decimal('subtotal', 14, 4)->default(0);
            $table->decimal('shipping_total', 14, 4)->default(0);
            $table->decimal('total', 14, 4)->default(0);

            $table->date('requested_delivery_date')->nullable();
            $table->date('promised_delivery_date')->nullable();
            $table->string('buyer_note', 1000)->nullable();
            $table->string('seller_note', 1000)->nullable();
            $table->string('decline_reason', 500)->nullable();

            $table->unsignedInteger('terms_version')->default(1);
            $table->unsignedInteger('lock_version')->default(0);
            $table->string('idempotency_key', 64)->nullable()->unique();
            $table->foreignId('replenishment_rule_id')->nullable();

            $table->timestamp('sent_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('reserved_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['buyer_organization_id', 'state']);
            $table->index(['seller_organization_id', 'state']);
            $table->index(['state', 'created_at']);
        });

        Schema::create('sp_supply_order_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supply_order_id')->constrained('sp_supply_orders')->cascadeOnDelete();
            $table->foreignId('offer_id')->constrained('sp_supply_offers');
            // Immutable snapshot of what the buyer saw when terms were accepted.
            $table->string('title_snapshot');
            $table->string('image_snapshot', 2048)->nullable();
            $table->string('unit_snapshot', 32);
            $table->string('source_type', 16);
            $table->decimal('requested_qty', 14, 4);
            $table->decimal('countered_qty', 14, 4)->nullable();
            $table->decimal('accepted_qty', 14, 4)->nullable();
            $table->decimal('shipped_qty', 14, 4)->default(0);
            $table->decimal('received_qty', 14, 4)->default(0);
            $table->decimal('rejected_qty', 14, 4)->default(0);
            $table->decimal('unit_price', 14, 4);
            $table->decimal('line_total', 14, 4)->default(0);
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();

            $table->index(['supply_order_id', 'sort']);
        });

        Schema::create('sp_supply_order_components', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supply_order_id')->constrained('sp_supply_orders')->cascadeOnDelete();
            $table->foreignId('supply_order_line_id')->constrained('sp_supply_order_lines')->cascadeOnDelete();
            $table->string('entity_type', 16);                     // item|product
            $table->unsignedBigInteger('entity_id');
            $table->decimal('quantity_per_seller_unit', 14, 4);
            $table->decimal('accepted_qty', 14, 4)->default(0);
            $table->decimal('reserved_qty', 14, 4)->default(0);
            $table->decimal('confirmed_qty', 14, 4)->default(0);
            $table->decimal('released_qty', 14, 4)->default(0);
            $table->string('state', 16)->default('pending');       // pending|reserved|partial|confirmed|released
            $table->timestamps();

            $table->unique(['supply_order_line_id', 'entity_type', 'entity_id'], 'sp_soc_line_entity_unique');
            $table->index(['supply_order_id', 'state']);
        });

        Schema::create('sp_shipments', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('supply_order_id')->constrained('sp_supply_orders')->cascadeOnDelete();
            $table->foreignId('seller_organization_id')->constrained('sp_organizations');
            $table->string('reference', 64)->nullable();
            $table->string('carrier', 64)->nullable();
            $table->string('tracking_number', 128)->nullable();
            $table->date('shipped_on')->nullable();
            $table->date('promised_on')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('sp_users')->nullOnDelete();
            $table->timestamps();

            $table->index(['supply_order_id', 'created_at']);
        });

        Schema::create('sp_shipment_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shipment_id')->constrained('sp_shipments')->cascadeOnDelete();
            $table->foreignId('supply_order_line_id')->constrained('sp_supply_order_lines')->cascadeOnDelete();
            $table->decimal('quantity', 14, 4);
            $table->timestamps();

            $table->unique(['shipment_id', 'supply_order_line_id'], 'sp_shipment_line_unique');
        });

        Schema::create('sp_goods_receipts', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('supply_order_id')->constrained('sp_supply_orders')->cascadeOnDelete();
            $table->foreignId('shipment_id')->nullable()->constrained('sp_shipments')->nullOnDelete();
            $table->foreignId('buyer_organization_id')->constrained('sp_organizations');
            $table->string('reference', 64)->nullable();
            $table->string('note', 1000)->nullable();
            $table->foreignId('received_by')->nullable()->constrained('sp_users')->nullOnDelete();
            $table->timestamp('received_at')->nullable();
            $table->timestamps();

            $table->index(['supply_order_id', 'created_at']);
        });

        Schema::create('sp_goods_receipt_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('goods_receipt_id')->constrained('sp_goods_receipts')->cascadeOnDelete();
            $table->foreignId('supply_order_line_id')->constrained('sp_supply_order_lines')->cascadeOnDelete();
            $table->string('target_type', 16);                     // product|item
            $table->unsignedBigInteger('target_id');
            $table->decimal('quantity', 14, 4);                    // accepted, stocked units
            $table->decimal('rejected_quantity', 14, 4)->default(0);
            $table->decimal('unit_cost', 14, 4);
            $table->string('discrepancy_reason', 500)->nullable();
            $table->unsignedBigInteger('movement_id')->nullable();
            $table->timestamps();

            $table->index(['goods_receipt_id']);
        });

        Schema::create('sp_supply_inventory_operations', function (Blueprint $table) {
            $table->id();
            // Database-enforced idempotency: the ledger table itself has none.
            $table->string('operation_key', 96)->unique();
            $table->foreignId('supply_order_id')->constrained('sp_supply_orders')->cascadeOnDelete();
            $table->foreignId('supply_order_line_id')->nullable()->constrained('sp_supply_order_lines')->cascadeOnDelete();
            $table->string('entity_type', 16)->nullable();
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->string('action', 24);                          // reserve|release|confirm|receive
            $table->decimal('quantity', 14, 4)->default(0);
            $table->unsignedBigInteger('movement_id')->nullable();
            $table->timestamps();

            $table->index(['supply_order_id', 'action']);
        });

        Schema::create('sp_supplier_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supply_order_id')->unique()->constrained('sp_supply_orders');
            $table->foreignId('buyer_organization_id')->constrained('sp_organizations');
            $table->foreignId('seller_organization_id')->constrained('sp_organizations');
            $table->unsignedTinyInteger('rating');                 // 1..5
            $table->unsignedTinyInteger('communication_rating')->nullable();
            $table->unsignedTinyInteger('accuracy_rating')->nullable();
            $table->unsignedTinyInteger('packaging_rating')->nullable();
            $table->string('comment', 2000)->nullable();
            $table->string('state', 16)->default('published');     // published|hidden
            $table->foreignId('created_by')->nullable()->constrained('sp_users')->nullOnDelete();
            $table->timestamps();

            $table->index(['seller_organization_id', 'state']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sp_supplier_reviews');
        Schema::dropIfExists('sp_supply_inventory_operations');
        Schema::dropIfExists('sp_goods_receipt_lines');
        Schema::dropIfExists('sp_goods_receipts');
        Schema::dropIfExists('sp_shipment_lines');
        Schema::dropIfExists('sp_shipments');
        Schema::dropIfExists('sp_supply_order_components');
        Schema::dropIfExists('sp_supply_order_lines');
        Schema::dropIfExists('sp_supply_orders');
    }
};
