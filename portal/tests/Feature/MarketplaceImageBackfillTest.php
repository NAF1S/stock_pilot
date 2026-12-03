<?php

namespace Tests\Feature;

use App\Marketplace\States;
use App\Models\Marketplace\SupplyOffer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\BuildsMarketplaceParties;
use Tests\TestCase;

class MarketplaceImageBackfillTest extends TestCase
{
    use RefreshDatabase, BuildsMarketplaceParties;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildParties();
        config(['marketplace.image.allow_private_hosts' => true]);
    }

    public function test_dry_run_reports_and_caches_nothing(): void
    {
        Http::fake();

        $offer = $this->publishedOffer($this->sellerA, $this->item($this->sellerA, 'Buckle', 5), [
            'image_url' => 'https://example.test/a.png',
        ]);

        $this->artisan('marketplace:backfill-images')->assertSuccessful();

        $this->assertSame(States::IMAGE_NONE, $offer->fresh()->image_state);
        Http::assertNothingSent();
    }

    public function test_apply_caches_pending_images_and_degrades_failures(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');

        Http::fake([
            'example.test/good.png' => Http::response($png, 200, ['Content-Type' => 'image/png']),
            'example.test/bad.png' => Http::response('nope', 200, ['Content-Type' => 'text/html']),
        ]);

        $good = $this->publishedOffer($this->sellerA, $this->item($this->sellerA, 'Good', 5), [
            'image_url' => 'https://example.test/good.png',
        ]);
        $bad = $this->publishedOffer($this->sellerA, $this->item($this->sellerA, 'Bad', 5), [
            'image_url' => 'https://example.test/bad.png',
        ]);

        $this->artisan('marketplace:backfill-images', ['--apply' => true])->assertSuccessful();

        $this->assertSame(States::IMAGE_READY, $good->fresh()->image_state);
        $this->assertNotNull($good->fresh()->image_asset_path);

        // A failed fetch degrades to the placeholder path, never a broken frame.
        $this->assertSame(States::IMAGE_DEGRADED, $bad->fresh()->image_state);
    }

    public function test_backfill_never_touches_inventory_or_the_ledger(): void
    {
        Http::fake(['*' => Http::response('x', 500)]);

        $item = $this->item($this->sellerA, 'Buckle', 12);
        $offer = $this->publishedOffer($this->sellerA, $item, ['image_url' => 'https://example.test/x.png']);

        $this->artisan('marketplace:backfill-images', ['--apply' => true])->assertSuccessful();

        $this->assertSame(12.0, $item->fresh()->quantity_on_hand);
        $this->assertSame(0, \App\Models\ItemMovement::withoutGlobalScope('organization')->count());
        $this->assertSame(SupplyOffer::where('id', $offer->id)->count(), 1);
    }
}
