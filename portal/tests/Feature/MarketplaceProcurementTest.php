<?php

namespace Tests\Feature;

use App\Marketplace\States;
use App\Models\BomLine;
use App\Models\Item;
use App\Models\ItemMovement;
use App\Models\Marketplace\SupplyOrder;
use App\Models\Marketplace\SupplyOrderLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsMarketplaceParties;
use Tests\TestCase;

/**
 * The whole buy/sell lifecycle, asserted through stock and the ledger.
 *
 * The rules this file exists to protect:
 *  - a request reserves nothing;
 *  - acceptance reserves once, under a distinct ref type;
 *  - shipping deducts only what shipped;
 *  - receiving adds to the BUYER only;
 *  - the seller's ledger is never rewritten, only appended to.
 */
class MarketplaceProcurementTest extends TestCase
{
    use RefreshDatabase, BuildsMarketplaceParties;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildParties();
    }

    private function requestOrder(\App\Models\Item|\App\Models\Product $source, float $qty, array $overrides = []): array
    {
        $offer = $this->publishedOffer($this->sellerA, $source, $overrides);

        return $this->actingAs($this->buyerUser)
            ->postJson('/api/purchases/send', ['offer_public_id' => $offer->public_id, 'qty' => $qty])
            ->assertCreated()
            ->json('order');
    }

    public function test_requesting_supply_moves_no_stock(): void
    {
        $item = $this->item($this->sellerA, 'Buckle', 50);

        $this->requestOrder($item, 10);

        $this->assertSame(50.0, $item->fresh()->quantity_on_hand);
        $this->assertSame(0.0, $item->fresh()->quantity_reserved);
        $this->assertSame(0, ItemMovement::where('ref_type', 'supply_order')->count());
    }

    public function test_request_does_not_create_buyer_stock(): void
    {
        $item = $this->item($this->sellerA, 'Buckle', 50);
        $buyerItemCount = Item::where('organization_id', $this->buyer->id)->count();

        $this->requestOrder($item, 10);

        $this->assertSame($buyerItemCount, Item::where('organization_id', $this->buyer->id)->count());
    }

    public function test_accepting_reserves_the_seller_stock_once(): void
    {
        $item = $this->item($this->sellerA, 'Buckle', 50);
        $order = $this->requestOrder($item, 10);

        $this->actingAs($this->sellerAUser)
            ->postJson('/api/selling/orders/'.$order['public_id'].'/accept')
            ->assertOk();

        $item->refresh();
        $this->assertSame(50.0, $item->quantity_on_hand, 'on-hand must not change on acceptance');
        $this->assertSame(10.0, $item->quantity_reserved);

        $movements = ItemMovement::where('ref_type', 'supply_order')->where('movement_type', 'reserve')->get();
        $this->assertCount(1, $movements);
        $this->assertSame(0.0, (float) $movements->first()->qty_delta);
        $this->assertSame(10.0, (float) $movements->first()->reserved_delta);
    }

    public function test_accepting_twice_does_not_double_reserve(): void
    {
        $item = $this->item($this->sellerA, 'Buckle', 50);
        $order = $this->requestOrder($item, 10);

        $this->actingAs($this->sellerAUser)->postJson('/api/selling/orders/'.$order['public_id'].'/accept')->assertOk();

        // A second accept is an illegal transition, not a silent no-op.
        $this->actingAs($this->sellerAUser)
            ->postJson('/api/selling/orders/'.$order['public_id'].'/accept')
            ->assertStatus(422);

        $this->assertSame(10.0, $item->fresh()->quantity_reserved);
    }

    public function test_partial_stock_still_accepts_and_reports_partial(): void
    {
        $item = $this->item($this->sellerA, 'Scarce', 4);
        $order = $this->requestOrder($item, 10);

        $this->actingAs($this->sellerAUser)
            ->postJson('/api/selling/orders/'.$order['public_id'].'/accept')
            ->assertOk();

        // Matches InventoryEngine's behaviour: full demand is reserved and the
        // shortfall is visible as negative available.
        $this->assertSame(10.0, $item->fresh()->quantity_reserved);
        $this->assertSame(-6.0, round($item->fresh()->available, 4));
    }

    public function test_shipping_deducts_only_the_shipped_quantity(): void
    {
        $item = $this->item($this->sellerA, 'Buckle', 50);
        $order = $this->requestOrder($item, 10);

        $this->actingAs($this->sellerAUser)->postJson('/api/selling/orders/'.$order['public_id'].'/accept')->assertOk();

        $line = SupplyOrderLine::firstOrFail();

        $this->actingAs($this->sellerAUser)
            ->postJson('/api/selling/orders/'.$order['public_id'].'/ship', [
                'lines' => [$line->id => 4],
            ])
            ->assertOk();

        $item->refresh();
        $this->assertSame(46.0, $item->quantity_on_hand, 'only 4 units leave the shelf');
        $this->assertSame(6.0, $item->quantity_reserved, 'the remaining 6 stay reserved');

        $confirm = ItemMovement::where('ref_type', 'supply_order')->where('movement_type', 'confirm')->firstOrFail();
        $this->assertSame(-4.0, (float) $confirm->qty_delta);
        $this->assertSame(-4.0, (float) $confirm->reserved_delta);
    }

    public function test_over_shipping_is_rejected_without_writes(): void
    {
        $item = $this->item($this->sellerA, 'Buckle', 50);
        $order = $this->requestOrder($item, 10);

        $this->actingAs($this->sellerAUser)->postJson('/api/selling/orders/'.$order['public_id'].'/accept')->assertOk();

        $line = SupplyOrderLine::firstOrFail();

        $before = $item->fresh()->quantity_on_hand;

        $this->actingAs($this->sellerAUser)
            ->postJson('/api/selling/orders/'.$order['public_id'].'/ship', ['lines' => [$line->id => 11]])
            ->assertStatus(422);

        $this->assertSame($before, $item->fresh()->quantity_on_hand);
        $this->assertSame(10.0, $item->fresh()->quantity_reserved);
    }

    public function test_receiving_adds_stock_to_the_buyer_only(): void
    {
        $sellerItem = $this->item($this->sellerA, 'Buckle', 50);
        $buyerItem = $this->item($this->buyer, 'Buckle', 0);

        $order = $this->requestOrder($sellerItem, 10);
        $this->actingAs($this->sellerAUser)->postJson('/api/selling/orders/'.$order['public_id'].'/accept')->assertOk();

        $line = SupplyOrderLine::firstOrFail();
        $this->actingAs($this->sellerAUser)
            ->postJson('/api/selling/orders/'.$order['public_id'].'/ship', ['lines' => [$line->id => 10]])
            ->assertOk();

        $sellerOnHandAfterShip = $sellerItem->fresh()->quantity_on_hand;

        $this->actingAs($this->buyerUser)
            ->postJson('/api/purchases/'.$order['public_id'].'/receipts', [
                'lines' => [[
                    'line_id' => $line->id,
                    'target_type' => 'item',
                    'target_id' => $buyerItem->id,
                    'quantity' => 10,
                ]],
            ])
            ->assertCreated();

        $this->assertSame(10.0, $buyerItem->fresh()->quantity_on_hand, 'buyer receives the goods');
        $this->assertSame($sellerOnHandAfterShip, $sellerItem->fresh()->quantity_on_hand, 'seller stock is untouched by receipt');

        $receiptMovement = ItemMovement::where('ref_type', 'marketplace_receipt')->firstOrFail();
        $this->assertSame(10.0, (float) $receiptMovement->qty_delta);
        $this->assertSame($this->buyer->id, $receiptMovement->organization_id);
    }

    public function test_receipt_rejects_a_target_from_another_organization(): void
    {
        $sellerItem = $this->item($this->sellerA, 'Buckle', 50);
        $foreignItem = $this->item($this->sellerB, 'Foreign', 0);

        $order = $this->requestOrder($sellerItem, 5);
        $this->actingAs($this->sellerAUser)->postJson('/api/selling/orders/'.$order['public_id'].'/accept')->assertOk();

        $line = SupplyOrderLine::firstOrFail();
        $this->actingAs($this->sellerAUser)
            ->postJson('/api/selling/orders/'.$order['public_id'].'/ship', ['lines' => [$line->id => 5]])
            ->assertOk();

        $this->actingAs($this->buyerUser)
            ->postJson('/api/purchases/'.$order['public_id'].'/receipts', [
                'lines' => [[
                    'line_id' => $line->id,
                    'target_type' => 'item',
                    'target_id' => $foreignItem->id,
                    'quantity' => 5,
                ]],
            ])
            ->assertStatus(422);

        $this->assertSame(0.0, $foreignItem->fresh()->quantity_on_hand);
    }

    public function test_receiving_more_than_shipped_is_rejected(): void
    {
        $sellerItem = $this->item($this->sellerA, 'Buckle', 50);
        $buyerItem = $this->item($this->buyer, 'Buckle', 0);

        $order = $this->requestOrder($sellerItem, 10);
        $this->actingAs($this->sellerAUser)->postJson('/api/selling/orders/'.$order['public_id'].'/accept')->assertOk();

        $line = SupplyOrderLine::firstOrFail();
        $this->actingAs($this->sellerAUser)
            ->postJson('/api/selling/orders/'.$order['public_id'].'/ship', ['lines' => [$line->id => 4]])
            ->assertOk();

        $this->actingAs($this->buyerUser)
            ->postJson('/api/purchases/'.$order['public_id'].'/receipts', [
                'lines' => [[
                    'line_id' => $line->id,
                    'target_type' => 'item',
                    'target_id' => $buyerItem->id,
                    'quantity' => 9,
                ]],
            ])
            ->assertStatus(422);

        $this->assertSame(0.0, $buyerItem->fresh()->quantity_on_hand);
    }

    public function test_cancelling_before_shipment_releases_the_reservation(): void
    {
        $item = $this->item($this->sellerA, 'Buckle', 50);
        $order = $this->requestOrder($item, 10);

        $this->actingAs($this->sellerAUser)->postJson('/api/selling/orders/'.$order['public_id'].'/accept')->assertOk();

        $this->actingAs($this->buyerUser)
            ->postJson('/api/purchases/'.$order['public_id'].'/cancel', ['reason' => 'No longer needed'])
            ->assertOk();

        $item->refresh();
        $this->assertSame(0.0, $item->quantity_reserved, 'reservation released');
        $this->assertSame(50.0, $item->quantity_on_hand, 'nothing left the shelf');

        $release = ItemMovement::withoutGlobalScope('organization')
            ->where('ref_type', 'supply_order')
            ->where('movement_type', 'release')
            ->firstOrFail();
        $this->assertSame(-10.0, (float) $release->reserved_delta);
        $this->assertNotNull($release->reversal_of, 'release points at the original reserve');
    }

    public function test_cancelling_after_shipment_is_refused(): void
    {
        $item = $this->item($this->sellerA, 'Buckle', 50);
        $order = $this->requestOrder($item, 5);

        $this->actingAs($this->sellerAUser)->postJson('/api/selling/orders/'.$order['public_id'].'/accept')->assertOk();
        $line = SupplyOrderLine::firstOrFail();
        $this->actingAs($this->sellerAUser)->postJson('/api/selling/orders/'.$order['public_id'].'/ship', ['lines' => [$line->id => 5]])->assertOk();

        $this->actingAs($this->buyerUser)
            ->postJson('/api/purchases/'.$order['public_id'].'/cancel', [])
            ->assertStatus(422);
    }

    public function test_full_lifecycle_completes_the_order(): void
    {
        $sellerItem = $this->item($this->sellerA, 'Buckle', 50);
        $buyerItem = $this->item($this->buyer, 'Buckle', 0);

        $order = $this->requestOrder($sellerItem, 6);
        $this->actingAs($this->sellerAUser)->postJson('/api/selling/orders/'.$order['public_id'].'/accept')->assertOk();

        $line = SupplyOrderLine::firstOrFail();
        $this->actingAs($this->sellerAUser)
            ->postJson('/api/selling/orders/'.$order['public_id'].'/ship', ['lines' => [$line->id => 6], 'carrier' => 'Pathao'])
            ->assertOk();

        $this->actingAs($this->buyerUser)
            ->postJson('/api/purchases/'.$order['public_id'].'/receipts', [
                'lines' => [[
                    'line_id' => $line->id,
                    'target_type' => 'item',
                    'target_id' => $buyerItem->id,
                    'quantity' => 6,
                ]],
            ])
            ->assertCreated();

        $final = SupplyOrder::firstOrFail();
        $this->assertSame(States::ORDER_COMPLETED, $final->state);
        $this->assertSame(States::RECEIPT_COMPLETE, $final->receipt_state);
    }

    public function test_counter_offer_moves_no_stock_and_requires_buyer_approval(): void
    {
        $item = $this->item($this->sellerA, 'Buckle', 50);
        $order = $this->requestOrder($item, 10);
        $line = SupplyOrderLine::firstOrFail();

        $this->actingAs($this->sellerAUser)
            ->postJson('/api/selling/orders/'.$order['public_id'].'/counter', [
                'note' => 'Price increased',
                'lines' => [['unit_price' => 30]],
            ])
            ->assertOk();

        $this->assertSame(0.0, $item->fresh()->quantity_reserved, 'a counteroffer reserves nothing');

        $this->actingAs($this->buyerUser)
            ->postJson('/api/purchases/'.$order['public_id'].'/accept-counter')
            ->assertOk();

        $this->assertSame(10.0, $item->fresh()->quantity_reserved);
    }

    public function test_declining_moves_no_stock(): void
    {
        $item = $this->item($this->sellerA, 'Buckle', 50);
        $order = $this->requestOrder($item, 10);

        $this->actingAs($this->sellerAUser)
            ->postJson('/api/selling/orders/'.$order['public_id'].'/decline', ['reason' => 'Out of stock'])
            ->assertOk();

        $this->assertSame(0.0, $item->fresh()->quantity_reserved);
        $this->assertSame(0, ItemMovement::count());
    }

    public function test_idempotency_key_prevents_duplicate_requests(): void
    {
        $offer = $this->publishedOffer($this->sellerA, $this->item($this->sellerA, 'Buckle', 50));

        $payload = ['offer_public_id' => $offer->public_id, 'qty' => 5, 'idempotency_key' => 'same-key-123'];

        $first = $this->actingAs($this->buyerUser)->postJson('/api/purchases/send', $payload)->assertCreated()->json('order.public_id');
        $second = $this->actingAs($this->buyerUser)->postJson('/api/purchases/send', $payload)->assertCreated()->json('order.public_id');

        $this->assertSame($first, $second);
        $this->assertSame(1, SupplyOrder::count());
    }

    public function test_combo_offer_reserves_its_sub_products_on_acceptance(): void
    {
        $belt = $this->product($this->sellerA, 'Belt', 20);
        $bag = $this->product($this->sellerA, 'Money Bag', 8);
        $combo = $this->product($this->sellerA, 'Belt Combo', 0);

        BomLine::create(['organization_id' => $this->sellerA->id, 'product_id' => $combo->id, 'component_product_id' => $belt->id, 'component_type' => 'product', 'quantity' => 1, 'item_id' => null]);
        BomLine::create(['organization_id' => $this->sellerA->id, 'product_id' => $combo->id, 'component_product_id' => $bag->id, 'component_type' => 'product', 'quantity' => 1, 'item_id' => null]);

        $order = $this->requestOrder($combo, 5);

        $this->actingAs($this->sellerAUser)
            ->postJson('/api/selling/orders/'.$order['public_id'].'/accept')
            ->assertOk();

        // Sub-products are reserved; the combo's own zero stock is reserved too,
        // matching how a WooCommerce order consumes a combo.
        $this->assertSame(5.0, $belt->fresh()->quantity_reserved);
        $this->assertSame(5.0, $bag->fresh()->quantity_reserved);
    }

    public function test_receiving_a_combo_adds_only_the_finished_product(): void
    {
        $belt = $this->product($this->sellerA, 'Belt', 20);
        $combo = $this->product($this->sellerA, 'Belt Combo', 0);

        BomLine::create(['organization_id' => $this->sellerA->id, 'product_id' => $combo->id, 'component_product_id' => $belt->id, 'component_type' => 'product', 'quantity' => 1, 'item_id' => null]);

        $buyerCombo = $this->product($this->buyer, 'Belt Combo', 0);

        $order = $this->requestOrder($combo, 3);
        $this->actingAs($this->sellerAUser)->postJson('/api/selling/orders/'.$order['public_id'].'/accept')->assertOk();

        $line = SupplyOrderLine::firstOrFail();
        $this->actingAs($this->sellerAUser)->postJson('/api/selling/orders/'.$order['public_id'].'/ship', ['lines' => [$line->id => 3]])->assertOk();

        $this->actingAs($this->buyerUser)
            ->postJson('/api/purchases/'.$order['public_id'].'/receipts', [
                'lines' => [[
                    'line_id' => $line->id,
                    'target_type' => 'product',
                    'target_id' => $buyerCombo->id,
                    'quantity' => 3,
                ]],
            ])
            ->assertCreated();

        $this->assertSame(3.0, $buyerCombo->fresh()->quantity_on_hand);
        // The receipt must not manufacture components for the buyer.
        $this->assertSame(0, \App\Models\BomLine::where('organization_id', $this->buyer->id)->count());
    }

    public function test_existing_woocommerce_ledger_rows_are_untouched(): void
    {
        $item = $this->item($this->sellerA, 'Buckle', 50);

        // A pre-existing order movement unrelated to the marketplace.
        $existing = ItemMovement::create([
            'organization_id' => $this->sellerA->id,
            'item_id' => $item->id,
            'movement_type' => 'initial',
            'qty_delta' => 50,
            'reserved_delta' => 0,
            'on_hand_after' => 50,
            'reserved_after' => 0,
            'ref_type' => 'seed',
            'reason' => 'fixture',
        ]);

        $order = $this->requestOrder($item, 5);
        $this->actingAs($this->sellerAUser)->postJson('/api/selling/orders/'.$order['public_id'].'/accept')->assertOk();

        $unchanged = ItemMovement::find($existing->id);

        $this->assertSame(50.0, (float) $unchanged->qty_delta);
        $this->assertSame('seed', $unchanged->ref_type);
        $this->assertSame($existing->created_at->toDateTimeString(), $unchanged->created_at->toDateTimeString());
    }

    public function test_every_stock_change_has_a_matching_ledger_row(): void
    {
        $sellerItem = $this->item($this->sellerA, 'Buckle', 50);
        $buyerItem = $this->item($this->buyer, 'Buckle', 0);

        $order = $this->requestOrder($sellerItem, 10);
        $this->actingAs($this->sellerAUser)->postJson('/api/selling/orders/'.$order['public_id'].'/accept')->assertOk();

        $line = SupplyOrderLine::firstOrFail();
        $this->actingAs($this->sellerAUser)->postJson('/api/selling/orders/'.$order['public_id'].'/ship', ['lines' => [$line->id => 10]])->assertOk();

        $this->actingAs($this->buyerUser)
            ->postJson('/api/purchases/'.$order['public_id'].'/receipts', [
                'lines' => [[
                    'line_id' => $line->id,
                    'target_type' => 'item',
                    'target_id' => $buyerItem->id,
                    'quantity' => 10,
                ]],
            ])
            ->assertCreated();

        // Seller: reserve + confirm. Buyer: purchase_in.
        // These are cross-tenant reads; the tenant scope would hide the seller's
        // rows from the currently authenticated buyer, so bypass it explicitly.
        $sellerNetOnHand = ItemMovement::withoutGlobalScope('organization')
            ->where('organization_id', $this->sellerA->id)
            ->where('item_id', $sellerItem->id)
            ->sum('qty_delta');

        $this->assertSame(-10.0, round((float) $sellerNetOnHand, 4));
        $this->assertSame(40.0, $sellerItem->fresh()->quantity_on_hand);

        $buyerNetOnHand = ItemMovement::withoutGlobalScope('organization')
            ->where('organization_id', $this->buyer->id)
            ->where('item_id', $buyerItem->id)
            ->sum('qty_delta');

        $this->assertSame(10.0, round((float) $buyerNetOnHand, 4));
        $this->assertSame(10.0, $buyerItem->fresh()->quantity_on_hand);
    }
}
