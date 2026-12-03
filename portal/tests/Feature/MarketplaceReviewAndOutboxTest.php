<?php

namespace Tests\Feature;

use App\Marketplace\States;
use App\Mail\SupplyNetworkNotice;
use App\Models\Marketplace\SupplierProfile;
use App\Models\Marketplace\SupplierReview;
use App\Models\Marketplace\SupplyOrder;
use App\Models\Marketplace\SupplyOrderLine;
use App\Services\Marketplace\MarketplaceOutboxDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Concerns\BuildsMarketplaceParties;
use Tests\TestCase;

/**
 * Reviews and outbox delivery — the two plan requirements that had a table but
 * no working path.
 */
class MarketplaceReviewAndOutboxTest extends TestCase
{
    use RefreshDatabase, BuildsMarketplaceParties;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildParties();
    }

    /** Drive an order to `completed` with the minimum necessary steps. */
    private function completedOrder(): SupplyOrder
    {
        $buyerItem = $this->item($this->buyer, 'Received Buckle', 0);
        $offer = $this->publishedOffer($this->sellerA, $this->item($this->sellerA, 'Supply Buckle', 100));

        $order = $this->actingAs($this->buyerUser)
            ->postJson('/api/purchases/send', ['offer_public_id' => $offer->public_id, 'qty' => 2])
            ->assertCreated()
            ->json('order');

        $this->actingAs($this->sellerAUser)->postJson('/api/selling/orders/'.$order['public_id'].'/accept')->assertOk();

        $line = SupplyOrderLine::firstOrFail();
        $this->actingAs($this->sellerAUser)
            ->postJson('/api/selling/orders/'.$order['public_id'].'/ship', ['lines' => [$line->id => 2]])
            ->assertOk();

        // Late binding is required: the key is "id".
        SupplyOrderLine::where('id', $line->id)->update(['shipped_qty' => 2]);

        $this->actingAs($this->buyerUser)
            ->postJson('/api/purchases/'.$order['public_id'].'/receipts', [
                'lines' => [[
                    'line_id' => $line->id,
                    'target_type' => 'item',
                    'target_id' => $buyerItem->id,
                    'quantity' => 2,
                ]],
            ])
            ->assertCreated();

        return SupplyOrder::where('public_id', $order['public_id'])->firstOrFail();
    }

    public function test_buyer_can_review_a_completed_order(): void
    {
        $order = $this->completedOrder();
        $this->assertSame(States::ORDER_COMPLETED, $order->state);

        $this->actingAs($this->buyerUser)
            ->postJson('/api/purchases/'.$order->public_id.'/review', [
                'rating' => 5,
                'comment' => 'Arrived in two days, well packed.',
            ])
            ->assertCreated()
            ->assertJsonPath('review.rating', 5);

        $this->assertSame(1, SupplierReview::count());
    }

    public function test_a_review_updates_the_supplier_aggregate(): void
    {
        $order = $this->completedOrder();

        $this->actingAs($this->buyerUser)
            ->postJson('/api/purchases/'.$order->public_id.'/review', ['rating' => 4])
            ->assertCreated();

        $profile = SupplierProfile::where('organization_id', $this->sellerA->id)->firstOrFail();

        $this->assertSame(1, (int) $profile->rating_count);
        $this->assertSame(4.0, (float) $profile->rating_average);
    }

    public function test_an_order_cannot_be_reviewed_twice(): void
    {
        $order = $this->completedOrder();

        $this->actingAs($this->buyerUser)
            ->postJson('/api/purchases/'.$order->public_id.'/review', ['rating' => 5])
            ->assertCreated();

        $this->actingAs($this->buyerUser)
            ->postJson('/api/purchases/'.$order->public_id.'/review', ['rating' => 1])
            ->assertStatus(422);

        $this->assertSame(1, SupplierReview::count());
    }

    public function test_an_incomplete_order_cannot_be_reviewed(): void
    {
        $offer = $this->publishedOffer($this->sellerA, $this->item($this->sellerA, 'Supply Buckle', 100));

        $order = $this->actingAs($this->buyerUser)
            ->postJson('/api/purchases/send', ['offer_public_id' => $offer->public_id, 'qty' => 2])
            ->assertCreated()
            ->json('order');

        $this->actingAs($this->buyerUser)
            ->postJson('/api/purchases/'.$order['public_id'].'/review', ['rating' => 5])
            ->assertStatus(422);
    }

    public function test_the_seller_cannot_review_themselves(): void
    {
        $order = $this->completedOrder();

        $this->actingAs($this->sellerAUser)
            ->postJson('/api/purchases/'.$order->public_id.'/review', ['rating' => 5])
            ->assertNotFound();
    }

    public function test_rating_must_be_between_one_and_five(): void
    {
        $order = $this->completedOrder();

        $this->actingAs($this->buyerUser)
            ->postJson('/api/purchases/'.$order->public_id.'/review', ['rating' => 9])
            ->assertStatus(422);
    }

    public function test_reviews_are_listed_for_a_discoverable_supplier(): void
    {
        $order = $this->completedOrder();

        $this->actingAs($this->buyerUser)
            ->postJson('/api/purchases/'.$order->public_id.'/review', ['rating' => 5, 'comment' => 'Good'])
            ->assertCreated();

        $this->actingAs($this->buyerUser)
            ->getJson('/api/marketplace/suppliers/'.$this->sellerA->id.'/reviews')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_reviews_for_a_non_discoverable_supplier_are_not_exposed(): void
    {
        // No published offers → the supplier is not in discovery.
        $this->actingAs($this->buyerUser)
            ->getJson('/api/marketplace/suppliers/'.$this->sellerB->id.'/reviews')
            ->assertNotFound();
    }

    public function test_a_request_enqueues_an_outbox_message_for_the_seller(): void
    {
        $offer = $this->publishedOffer($this->sellerA, $this->item($this->sellerA, 'Supply Buckle', 100));

        $this->actingAs($this->buyerUser)
            ->postJson('/api/purchases/send', ['offer_public_id' => $offer->public_id, 'qty' => 2])
            ->assertCreated();

        $this->assertSame(1, \App\Models\Marketplace\SupplyOutboxMessage::where('event_type', 'supply.requested')->count());
    }

    public function test_draining_the_outbox_emails_the_seller(): void
    {
        Mail::fake();

        $offer = $this->publishedOffer($this->sellerA, $this->item($this->sellerA, 'Supply Buckle', 100));

        $this->actingAs($this->buyerUser)
            ->postJson('/api/purchases/send', ['offer_public_id' => $offer->public_id, 'qty' => 2])
            ->assertCreated();

        $result = app(MarketplaceOutboxDispatcher::class)->drain();

        $this->assertSame(1, $result['sent']);
        Mail::assertSent(SupplyNetworkNotice::class, fn ($mail) => $mail->hasTo($this->sellerAUser->email));
    }

    public function test_draining_twice_does_not_resend(): void
    {
        Mail::fake();

        $offer = $this->publishedOffer($this->sellerA, $this->item($this->sellerA, 'Supply Buckle', 100));

        $this->actingAs($this->buyerUser)
            ->postJson('/api/purchases/send', ['offer_public_id' => $offer->public_id, 'qty' => 2])
            ->assertCreated();

        app(MarketplaceOutboxDispatcher::class)->drain();
        $second = app(MarketplaceOutboxDispatcher::class)->drain();

        $this->assertSame(0, $second['sent']);
        Mail::assertSentCount(1);
    }

    public function test_a_mail_failure_does_not_undo_the_request(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP down'));

        $offer = $this->publishedOffer($this->sellerA, $this->item($this->sellerA, 'Supply Buckle', 100));

        $this->actingAs($this->buyerUser)
            ->postJson('/api/purchases/send', ['offer_public_id' => $offer->public_id, 'qty' => 2])
            ->assertCreated();

        $result = app(MarketplaceOutboxDispatcher::class)->drain();

        $this->assertSame(1, $result['failed']);
        // The business change survives: the order still exists.
        $this->assertSame(1, SupplyOrder::count());
        $this->assertNull(\App\Models\Marketplace\SupplyOutboxMessage::firstOrFail()->delivered_at);
    }

    public function test_a_held_seller_is_not_emailed(): void
    {
        Mail::fake();

        $offer = $this->publishedOffer($this->sellerA, $this->item($this->sellerA, 'Supply Buckle', 100));

        $this->actingAs($this->buyerUser)
            ->postJson('/api/purchases/send', ['offer_public_id' => $offer->public_id, 'qty' => 2])
            ->assertCreated();

        $this->sellerA->forceFill(['status' => 'on_hold'])->save();

        $result = app(MarketplaceOutboxDispatcher::class)->drain();

        $this->assertSame(0, $result['sent']);
        Mail::assertNothingSent();
    }
}
