<?php

namespace Tests\Feature;

use App\Marketplace\States;
use App\Models\Organization;
use App\Models\Product;
use App\Models\StoreConnection;
use App\Services\Marketplace\OfferImageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\BuildsMarketplaceParties;
use Tests\TestCase;

/**
 * Proves the WooCommerce image actually reaches the buyer-facing catalogue.
 *
 * The plugin sends `image` from `wp_get_attachment_image_url()`. This test walks
 * the real path: signed webhook -> ProductSyncProcessor -> sp_products.image_url
 * -> supply offer -> cached portal image -> catalogue payload.
 */
class MarketplaceImageTest extends TestCase
{
    use RefreshDatabase, BuildsMarketplaceParties;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildParties();
    }

    private function signedStore(Organization $org, string $apiKey = 'img_key_demo'): StoreConnection
    {
        return StoreConnection::create([
            'organization_id' => $org->id,
            'name' => 'Demo Shop',
            'store_url' => 'http://127.0.0.1:8080',
            'api_key' => $apiKey,
            'api_secret' => str_repeat('k', 40),
        ]);
    }

    /**
     * @return array{0: array<string, string>, 1: string}
     */
    private function signedHeaders(StoreConnection $store, string $apiKey, string $body): array
    {
        $timestamp = (string) time();
        $nonce = bin2hex(random_bytes(8));
        $eventId = 'evt_'.uniqid();

        $signature = base64_encode(hash_hmac('sha256', "{$timestamp}:{$nonce}:{$eventId}:{$body}", $store->api_secret, true));

        return [[
            'X-Api-Key' => $apiKey,
            'X-Timestamp' => $timestamp,
            'X-Nonce' => $nonce,
            'X-Event-Id' => $eventId,
            'X-Signature' => $signature,
            'Content-Type' => 'application/json',
        ], $eventId];
    }

    public function test_woocommerce_product_image_flows_into_a_supply_offer_and_catalogue(): void
    {
        $store = $this->signedStore($this->sellerA, 'img_key_501');

        $payload = [
            'product' => [
                'id' => 501,
                'name' => 'Handstitched Wallet',
                'slug' => 'handstitched-wallet',
                'sku' => 'WALLET-501',
                'type' => 'simple',
                'status' => 'publish',
                'price' => 1200,
                'regular_price' => 1200,
                'sale_price' => null,
                'stock_status' => 'instock',
                'stock_quantity' => 12,
                'categories' => [['id' => 1, 'name' => 'Wallets']],
                // This is exactly the key class-spw-payload.php sends.
                'image' => 'http://127.0.0.1:8080/wp-content/uploads/wallet.jpg',
                'date_modified' => now()->toIso8601String(),
            ],
        ];

        $body = json_encode($payload);
        [$headers] = $this->signedHeaders($store, 'img_key_501', $body);

        $serverVars = [
            'HTTP_X_API_KEY' => $headers['X-Api-Key'],
            'HTTP_X_TIMESTAMP' => $headers['X-Timestamp'],
            'HTTP_X_NONCE' => $headers['X-Nonce'],
            'HTTP_X_EVENT_ID' => $headers['X-Event-Id'],
            'HTTP_X_SIGNATURE' => $headers['X-Signature'],
            'CONTENT_TYPE' => 'application/json',
        ];

        $this->call('POST', '/api/webhooks/products', [], [], [], $serverVars, $body)
            ->assertOk();

        $product = Product::where('organization_id', $this->sellerA->id)->where('woo_product_id', 501)->firstOrFail();
        $this->assertSame('http://127.0.0.1:8080/wp-content/uploads/wallet.jpg', $product->image_url);

        // The seller publishes it with its synced image.
        $offer = $this->publishedOffer($this->sellerA, $product, [
            'image_url' => $product->image_url,
            'image_state' => States::IMAGE_NONE,
        ]);

        // Cache the remote image (HTTP is allowed here via the private-host flag).
        config(['marketplace.image.allow_private_hosts' => true]);

        Http::fake([
            '127.0.0.1:8080/*' => Http::response(
                // 1x1 PNG
                base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='),
                200,
                ['Content-Type' => 'image/png'],
            ),
        ]);

        $result = app(OfferImageService::class)->refresh($offer->fresh());

        $this->assertSame(States::IMAGE_READY, $result['state']);
        $this->assertSame(States::IMAGE_READY, $offer->fresh()->image_state);
        $this->assertNotNull($offer->fresh()->image_asset_path);

        // The buyer's catalogue returns the portal-hosted URL, not the seller's host.
        $row = collect($this->actingAs($this->buyerUser)->getJson('/api/marketplace/offers')->json('data'))
            ->firstWhere('public_id', $offer->public_id);

        $this->assertNotNull($row);
        $this->assertStringContainsString('/api/marketplace/offer-images/'.$offer->public_id, $row['image_url']);
        $this->assertStringNotContainsString('127.0.0.1:8080', $row['image_url']);
    }

    public function test_failed_image_fetch_degrades_to_a_placeholder_not_a_broken_image(): void
    {
        config(['marketplace.image.allow_private_hosts' => true]);

        Http::fake(['*' => Http::response('not an image', 200, ['Content-Type' => 'text/html'])]);

        $offer = $this->publishedOffer($this->sellerA, $this->product($this->sellerA, 'Wallet'), [
            'image_url' => 'https://example.test/broken.jpg',
        ]);

        $result = app(OfferImageService::class)->refresh($offer->fresh());

        $this->assertSame(States::IMAGE_DEGRADED, $result['state']);
        $this->assertSame(States::IMAGE_DEGRADED, $offer->fresh()->image_state);
        $this->assertNull($offer->fresh()->image_asset_path, 'no half-written cache file');
    }

    public function test_image_service_refuses_private_hosts_in_production_mode(): void
    {
        config(['marketplace.image.allow_private_hosts' => false]);

        $service = app(OfferImageService::class);

        $this->expectException(\RuntimeException::class);

        $service->assertSafeUrl('http://192.168.1.10/wordpress/wallet.jpg');
    }

    public function test_image_service_refuses_non_http_schemes(): void
    {
        $this->expectException(\RuntimeException::class);

        app(OfferImageService::class)->assertSafeUrl('file:///etc/passwd');
    }

    public function test_oversized_or_svg_payloads_are_rejected(): void
    {
        $service = app(OfferImageService::class);

        $this->expectException(\RuntimeException::class);

        // A valid-syntax SVG is still refused: it can carry script.
        $service->extensionFor('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
    }

    public function test_offer_without_an_image_still_renders_a_stable_placeholder(): void
    {
        $offer = $this->publishedOffer($this->sellerA, $this->item($this->sellerA, 'No Image Item', 10), [
            'image_url' => null,
        ]);

        $row = collect($this->actingAs($this->buyerUser)->getJson('/api/marketplace/offers')->json('data'))
            ->firstWhere('public_id', $offer->public_id);

        $this->assertNotNull($row);
        $this->assertNull($row['image_url'], 'UI must fall back to its placeholder, not a broken frame');
    }
}
