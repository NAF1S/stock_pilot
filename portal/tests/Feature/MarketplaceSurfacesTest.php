<?php

namespace Tests\Feature;

use App\Marketplace\States;
use App\Models\Marketplace\SupplyOffer;
use App\Models\Marketplace\SupplyOrder;
use App\Models\Marketplace\SupplyOrderLine;
use App\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsMarketplaceParties;
use Tests\TestCase;

/**
 * The read surfaces and small actions that had no coverage: supplier directory,
 * supplier detail, seller availability, and external payment recording.
 */
class MarketplaceSurfacesTest extends TestCase
{
    use RefreshDatabase, BuildsMarketplaceParties;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildParties();
    }

    public function test_supplier_directory_lists_only_visible_suppliers(): void
    {
        $this->publishedOffer($this->sellerA, $this->item($this->sellerA, 'Buckle', 50));
        $this->publishedOffer($this->qa, $this->item($this->qa, 'QA Item', 50));

        $rows = $this->actingAs($this->buyerUser)->getJson('/api/marketplace/suppliers')->assertOk()->json('data');

        $ids = collect($rows)->pluck('id');

        $this->assertTrue($ids->contains($this->sellerA->id));
        $this->assertFalse($ids->contains($this->qa->id), 'QA tenants must never appear in the directory');
    }

    public function test_supplier_detail_returns_public_offers_only(): void
    {
        $this->publishedOffer($this->sellerA, $this->item($this->sellerA, 'Buckle', 50));
        $this->publishedOffer($this->sellerA, $this->item($this->sellerA, 'Draft Item', 50), ['state' => States::OFFER_DRAFT]);

        $response = $this->actingAs($this->buyerUser)
            ->getJson('/api/marketplace/suppliers/'.$this->sellerA->id)
            ->assertOk();

        $this->assertCount(1, $response->json('offers'));
        $this->assertStringNotContainsString('quantity_on_hand', $response->getContent());
    }

    public function test_supplier_detail_404s_without_a_discoverable_offer(): void
    {
        $this->actingAs($this->buyerUser)
            ->getJson('/api/marketplace/suppliers/'.$this->sellerB->id)
            ->assertNotFound();
    }

    public function test_seller_availability_reports_remaining_and_physical_stock(): void
    {
        $sellerItem = $this->item($this->sellerA, 'Buckle', 30);
        $offer = $this->publishedOffer($this->sellerA, $sellerItem);

        $order = $this->actingAs($this->buyerUser)
            ->postJson('/api/purchases/send', ['offer_public_id' => $offer->public_id, 'qty' => 4])
            ->assertCreated()
            ->json('order');

        $this->actingAs($this->sellerAUser)->postJson('/api/selling/orders/'.$order['public_id'].'/accept')->assertOk();

        $rows = $this->actingAs($this->sellerAUser)
            ->getJson('/api/selling/orders/'.$order['public_id'].'/availability')
            ->assertOk()
            ->json('lines');

        $this->assertSame(4, $rows[0]['remaining_to_ship']);
        $this->assertSame(26, $rows[0]['available_now']);
    }

    public function test_buyer_cannot_read_seller_availability(): void
    {
        $offer = $this->publishedOffer($this->sellerA, $this->item($this->sellerA, 'Buckle', 30));

        $order = $this->actingAs($this->buyerUser)
            ->postJson('/api/purchases/send', ['offer_public_id' => $offer->public_id, 'qty' => 2])
            ->assertCreated()
            ->json('order');

        $this->actingAs($this->buyerUser)
            ->getJson('/api/selling/orders/'.$order['public_id'].'/availability')
            ->assertNotFound();
    }

    public function test_buyer_records_external_payment_without_moving_money(): void
    {
        $offer = $this->publishedOffer($this->sellerA, $this->item($this->sellerA, 'Buckle', 30));

        $order = $this->actingAs($this->buyerUser)
            ->postJson('/api/purchases/send', ['offer_public_id' => $offer->public_id, 'qty' => 2])
            ->assertCreated()
            ->json('order');

        $this->actingAs($this->buyerUser)
            ->postJson('/api/purchases/'.$order['public_id'].'/payment', ['state' => 'paid', 'reference' => 'BKASH-123'])
            ->assertOk()
            ->assertJsonPath('order.payment_state', 'paid');

        // Payment state is metadata only: nothing in the ledger changes.
        $this->assertSame(0, \App\Models\ItemMovement::withoutGlobalScope('organization')->count());
    }

    public function test_seller_cannot_record_the_buyers_payment(): void
    {
        $offer = $this->publishedOffer($this->sellerA, $this->item($this->sellerA, 'Buckle', 30));

        $order = $this->actingAs($this->buyerUser)
            ->postJson('/api/purchases/send', ['offer_public_id' => $offer->public_id, 'qty' => 2])
            ->assertCreated()
            ->json('order');

        $this->actingAs($this->sellerAUser)
            ->postJson('/api/purchases/'.$order['public_id'].'/payment', ['state' => 'paid'])
            ->assertNotFound();
    }

    public function test_partial_receipts_accumulate_correctly(): void
    {
        $sellerItem = $this->item($this->sellerA, 'Buckle', 30);
        $buyerItem = $this->item($this->buyer, 'Buckle', 0);
        $offer = $this->publishedOffer($this->sellerA, $sellerItem);

        $order = $this->actingAs($this->buyerUser)
            ->postJson('/api/purchases/send', ['offer_public_id' => $offer->public_id, 'qty' => 10])
            ->assertCreated()
            ->json('order');

        $this->actingAs($this->sellerAUser)->postJson('/api/selling/orders/'.$order['public_id'].'/accept')->assertOk();
        $line = SupplyOrderLine::firstOrFail();

        // Ship 6 of 10, receive 4 of those 6, then receive the last 2.
        $this->actingAs($this->sellerAUser)
            ->postJson('/api/selling/orders/'.$order['public_id'].'/ship', ['lines' => [$line->id => 6]])
            ->assertOk();

        $this->actingAs($this->buyerUser)
            ->postJson('/api/purchases/'.$order['public_id'].'/receipts', [
                'lines' => [['line_id' => $line->id, 'target_type' => 'item', 'target_id' => $buyerItem->id, 'quantity' => 4]],
            ])
            ->assertCreated();

        $this->assertSame(4.0, $buyerItem->fresh()->quantity_on_hand);

        $this->actingAs($this->buyerUser)
            ->postJson('/api/purchases/'.$order['public_id'].'/receipts', [
                'lines' => [['line_id' => $line->id, 'target_type' => 'item', 'target_id' => $buyerItem->id, 'quantity' => 2]],
            ])
            ->assertCreated();

        $this->assertSame(6.0, $buyerItem->fresh()->quantity_on_hand);
        $this->assertSame(6.0, SupplyOrderLine::firstOrFail()->received_qty);
    }

    public function test_rejected_quantity_is_not_stocked_but_closes_the_line(): void
    {
        $sellerItem = $this->item($this->sellerA, 'Buckle', 30);
        $buyerItem = $this->item($this->buyer, 'Buckle', 0);
        $offer = $this->publishedOffer($this->sellerA, $sellerItem);

        $order = $this->actingAs($this->buyerUser)
            ->postJson('/api/purchases/send', ['offer_public_id' => $offer->public_id, 'qty' => 4])
            ->assertCreated()
            ->json('order');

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
                    'quantity' => 3,
                    'rejected_quantity' => 1,
                    'discrepancy_reason' => 'One damaged in transit',
                ]],
            ])
            ->assertCreated();

        // Damaged goods are a discrepancy, never a stock receipt.
        $this->assertSame(3.0, $buyerItem->fresh()->quantity_on_hand);
        $this->assertSame(1.0, SupplyOrderLine::firstOrFail()->rejected_qty);
        $this->assertSame(States::ORDER_COMPLETED, SupplyOrder::firstOrFail()->state);
    }

    public function test_seller_order_list_only_shows_their_orders(): void
    {
        $offerA = $this->publishedOffer($this->sellerA, $this->item($this->sellerA, 'A Buckle', 30));
        $offerB = $this->publishedOffer($this->sellerB, $this->item($this->sellerB, 'B Buckle', 30));

        $this->actingAs($this->buyerUser)->postJson('/api/purchases/send', ['offer_public_id' => $offerA->public_id, 'qty' => 1])->assertCreated();
        $this->actingAs($this->buyerUser)->postJson('/api/purchases/send', ['offer_public_id' => $offerB->public_id, 'qty' => 1])->assertCreated();

        $rows = $this->actingAs($this->sellerAUser)->getJson('/api/selling/orders')->assertOk()->json('data');

        $this->assertCount(1, $rows);
    }

    public function test_forecast_run_uses_the_real_org_store_and_a_supplier_aware_horizon(): void
    {
        $store = \App\Models\StoreConnection::create([
            'organization_id' => $this->buyer->id,
            'name' => 'Buyer Store',
            'store_url' => 'https://buyer.test',
            'api_key' => 'forecast_key',
            'api_secret' => str_repeat('f', 40),
        ]);

        // A long lead time and cover must stretch the forecast horizon past 14.
        $this->publishedOffer($this->sellerA, $this->item($this->sellerA, 'Buckle', 50), ['lead_time_days' => 30]);

        \App\Models\Marketplace\ReplenishmentRule::create([
            'organization_id' => $this->buyer->id,
            'entity_type' => 'item',
            'entity_id' => $this->item($this->buyer, 'Mine', 5)->id,
            'cover_days' => 45,
            'review_period_days' => 10,
        ]);

        config([
            'services.modal.train_url' => 'https://modal.test/train',
            'services.modal.train_token' => 'test-token',
        ]);

        \Illuminate\Support\Facades\Http::fake(['modal.test/*' => \Illuminate\Support\Facades\Http::response(['ok' => true], 200)]);

        $run = \App\Models\ComputeRun::create([
            'organization_id' => $this->buyer->id,
            'status' => 'queued',
        ]);

        (new \App\Jobs\RunForecastJob($run->id))->handle();

        \Illuminate\Support\Facades\Http::assertSent(function ($request) use ($store) {
            return (int) $request['store_id'] === $store->id
                && (int) $request['periods'] >= 85; // 45 + 10 + 30 lead
        });
    }
}
