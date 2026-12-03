<?php

namespace Tests\Feature;

use App\Marketplace\States;
use App\Models\Marketplace\SupplyOffer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsMarketplaceParties;
use Tests\TestCase;

/**
 * The marketplace is the one place a tenant reads another tenant's data, so the
 * boundary is tested from the outside (HTTP) rather than by inspecting models.
 */
class MarketplaceIsolationTest extends TestCase
{
    use RefreshDatabase, BuildsMarketplaceParties;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildParties();
    }

    public function test_buyer_sees_published_offers_from_other_organizations(): void
    {
        $offer = $this->publishedOffer($this->sellerA, $this->product($this->sellerA, 'Wallet'));

        $response = $this->actingAs($this->buyerUser)->getJson('/api/marketplace/offers')->assertOk();

        $ids = collect($response->json('data'))->pluck('public_id');
        $this->assertTrue($ids->contains($offer->public_id));
    }

    public function test_buyer_never_sees_their_own_offers_in_the_catalog(): void
    {
        $own = $this->publishedOffer($this->buyer, $this->product($this->buyer, 'Own Wallet'));

        $ids = collect($this->actingAs($this->buyerUser)->getJson('/api/marketplace/offers')->json('data'))
            ->pluck('public_id');

        $this->assertFalse($ids->contains($own->public_id));
    }

    public function test_draft_offer_is_invisible_to_other_tenants(): void
    {
        $draft = $this->publishedOffer($this->sellerA, $this->product($this->sellerA, 'Secret'), ['state' => States::OFFER_DRAFT]);

        $this->actingAs($this->buyerUser)
            ->getJson('/api/marketplace/offers/'.$draft->public_id)
            ->assertNotFound();
    }

    public function test_seller_can_still_read_their_own_draft(): void
    {
        $draft = $this->publishedOffer($this->sellerA, $this->product($this->sellerA, 'Secret'), ['state' => States::OFFER_DRAFT]);

        $this->actingAs($this->sellerAUser)
            ->getJson('/api/marketplace/offers/'.$draft->public_id)
            ->assertOk();
    }

    public function test_expired_offer_is_invisible(): void
    {
        $expired = $this->publishedOffer($this->sellerA, $this->product($this->sellerA, 'Old'), ['expires_at' => now()->subDay()]);

        $this->actingAs($this->buyerUser)
            ->getJson('/api/marketplace/offers/'.$expired->public_id)
            ->assertNotFound();
    }

    public function test_qa_tenant_offers_never_appear_in_discovery(): void
    {
        $qaOffer = $this->publishedOffer($this->qa, $this->product($this->qa, 'QA Product'));

        $ids = collect($this->actingAs($this->buyerUser)->getJson('/api/marketplace/offers')->json('data'))
            ->pluck('public_id');

        $this->assertFalse($ids->contains($qaOffer->public_id));

        $this->actingAs($this->buyerUser)
            ->getJson('/api/marketplace/offers/'.$qaOffer->public_id)
            ->assertNotFound();
    }

    public function test_seller_from_a_held_organization_disappears_from_discovery(): void
    {
        $offer = $this->publishedOffer($this->sellerA, $this->product($this->sellerA, 'Wallet'));

        $this->sellerA->forceFill(['status' => 'on_hold'])->save();

        $ids = collect($this->actingAs($this->buyerUser)->getJson('/api/marketplace/offers')->json('data'))
            ->pluck('public_id');

        $this->assertFalse($ids->contains($offer->public_id));
    }

    public function test_offer_payload_never_exposes_private_seller_fields(): void
    {
        $product = $this->product($this->sellerA, 'Wallet', onHand: 40, cost: 7);
        $offer = $this->publishedOffer($this->sellerA, $product, [
            'image_url' => 'https://example.test/wallet.jpg',
        ]);

        $body = $this->actingAs($this->buyerUser)
            ->getJson('/api/marketplace/offers/'.$offer->public_id)
            ->assertOk()
            ->getContent();

        foreach (['quantity_on_hand', 'material_cost', 'payload', 'bom_lines', 'api_secret', 'cost"'] as $private) {
            $this->assertStringNotContainsString($private, $body, "Payload leaked private field: {$private}");
        }

        // The seller's internal product id must not be exposed either.
        $this->assertStringNotContainsString('"source_id"', $body);
    }

    public function test_nonparticipant_cannot_open_a_supply_order(): void
    {
        $offer = $this->publishedOffer($this->sellerA, $this->product($this->sellerA, 'Wallet'));

        $this->actingAs($this->buyerUser)
            ->postJson('/api/purchases/send', ['offer_public_id' => $offer->public_id, 'qty' => 5])
            ->assertCreated();

        $order = \App\Models\Marketplace\SupplyOrder::firstOrFail();

        $outsider = $this->user($this->sellerB, 'outsider@test.local');

        $this->actingAs($outsider)
            ->getJson('/api/purchases/'.$order->public_id)
            ->assertNotFound();
    }

    public function test_buyer_cannot_act_as_the_seller_on_their_own_order(): void
    {
        $offer = $this->publishedOffer($this->sellerA, $this->product($this->sellerA, 'Wallet'));

        $order = $this->actingAs($this->buyerUser)
            ->postJson('/api/purchases/send', ['offer_public_id' => $offer->public_id, 'qty' => 5])
            ->assertCreated()
            ->json('order');

        // The buyer must not be able to accept on the seller's behalf.
        $this->actingAs($this->buyerUser)
            ->postJson('/api/selling/orders/'.$order['public_id'].'/accept')
            ->assertNotFound();
    }

    public function test_self_trade_is_refused(): void
    {
        $offer = $this->publishedOffer($this->sellerA, $this->product($this->sellerA, 'Wallet'));

        $this->actingAs($this->sellerAUser)
            ->postJson('/api/purchases/send', ['offer_public_id' => $offer->public_id, 'qty' => 1])
            ->assertStatus(422);
    }

    public function test_staff_cannot_publish_offers(): void
    {
        $staff = $this->user($this->sellerA, 'staff@test.local', 'staff');
        $offer = $this->publishedOffer($this->sellerA, $this->product($this->sellerA, 'Wallet'), ['state' => States::OFFER_DRAFT]);

        $this->actingAs($staff)
            ->postJson('/api/selling/offers/'.$offer->public_id.'/publish')
            ->assertForbidden();
    }

    public function test_cannot_publish_another_organizations_inventory(): void
    {
        $foreignProduct = $this->product($this->sellerB, 'Foreign Product');

        $this->actingAs($this->sellerAUser)
            ->postJson('/api/selling/offers', [
                'source_type' => 'product',
                'source_id' => $foreignProduct->id,
                'title' => 'Stolen',
                'unit' => 'pcs',
                'currency' => 'BDT',
                'unit_price' => 10,
                'min_order_qty' => 1,
                'order_multiple' => 1,
                'lead_time_days' => 1,
                'availability_visibility' => 'hidden',
            ])
            ->assertStatus(422);
    }

    public function test_discontinued_inventory_cannot_be_listed(): void
    {
        $product = $this->product($this->sellerA, 'Retired');
        $product->forceFill(['is_discontinued' => true])->save();

        $this->actingAs($this->sellerAUser)
            ->postJson('/api/selling/offers', [
                'source_type' => 'product',
                'source_id' => $product->id,
                'title' => 'Retired',
                'unit' => 'pcs',
                'currency' => 'BDT',
                'unit_price' => 10,
                'min_order_qty' => 1,
                'order_multiple' => 1,
                'lead_time_days' => 1,
                'availability_visibility' => 'hidden',
            ])
            ->assertStatus(422);
    }

    public function test_private_whatsapp_number_is_not_shared(): void
    {
        // sellerB has no number at all.
        $offer = $this->publishedOffer($this->sellerB, $this->product($this->sellerB, 'Bag'));

        $body = $this->actingAs($this->buyerUser)
            ->getJson('/api/marketplace/offers/'.$offer->public_id)
            ->assertOk();

        $this->assertNull($body->json('offer.whatsapp_link'));
        $this->assertNull($body->json('supplier.whatsapp_number'));
    }

    public function test_public_whatsapp_number_produces_a_chat_link(): void
    {
        $offer = $this->publishedOffer($this->sellerA, $this->product($this->sellerA, 'Wallet'));

        $body = $this->actingAs($this->buyerUser)
            ->getJson('/api/marketplace/offers/'.$offer->public_id)
            ->assertOk();

        $link = $body->json('offer.whatsapp_link');

        $this->assertNotNull($link);
        $this->assertStringStartsWith('https://wa.me/8801711111111?text=', $link);
        $this->assertStringContainsString('Northern%20Traders', $link);
    }

    public function test_hidden_whatsapp_visibility_suppresses_the_link(): void
    {
        $this->sellerA->forceFill(['whatsapp_visibility' => States::WHATSAPP_HIDDEN])->save();
        $offer = $this->publishedOffer($this->sellerA, $this->product($this->sellerA, 'Wallet'));

        $body = $this->actingAs($this->buyerUser)
            ->getJson('/api/marketplace/offers/'.$offer->public_id)
            ->assertOk();

        $this->assertNull($body->json('offer.whatsapp_link'));
    }

    public function test_unauthenticated_requests_are_rejected(): void
    {
        $this->getJson('/api/marketplace/offers')->assertUnauthorized();
    }

    public function test_removed_offer_image_route_refuses_other_tenants(): void
    {
        $offer = $this->publishedOffer($this->sellerA, $this->product($this->sellerA, 'Wallet'), ['state' => States::OFFER_DRAFT]);

        // Draft: not discoverable by the buyer, so the image must 404 too.
        $this->actingAs($this->buyerUser)
            ->get('/api/marketplace/offer-images/'.$offer->public_id)
            ->assertNotFound();
    }
}
