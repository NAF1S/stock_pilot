<?php

namespace App\Services\Marketplace;

use App\Marketplace\States;
use App\Models\Marketplace\SupplyOffer;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Fetches a seller's product image once, and serves it from the portal.
 *
 * Why this exists: a WooCommerce image URL points at the seller's own host. It
 * may be HTTP-only, hotlink-blocked, private, or — on a local test box —
 * `http://192.168.x.x/...`, which no other tenant's browser can ever reach. So
 * cross-tenant catalogue images must be copied into portal storage and served by
 * the portal, not hotlinked.
 *
 * Failure is never fatal: the offer keeps its original URL and is marked
 * `degraded`, so the UI shows a deliberate placeholder instead of a broken frame.
 *
 * Security: this is an outbound fetch of a user-supplied URL, i.e. an SSRF sink.
 * Private/link-local targets are refused unless explicitly allowed for local
 * testing, redirects are capped, and the response must decode as a real raster
 * image.
 */
class OfferImageService
{
    public const DISK_DIR = 'marketplace/offers';

    private const MAX_BYTES = 5 * 1024 * 1024;

    private const CONNECT_TIMEOUT = 5;

    private const READ_TIMEOUT = 10;

    /** Formats we will re-serve. SVG is excluded on purpose (script carrier). */
    private const ALLOWED_MIME = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    ];

    private bool $allowPrivateTargets;

    public function __construct(?bool $allowPrivateTargets = null)
    {
        // A constructor-injected bool cannot be resolved from config by the
        // container, so read the config here unless a caller (tests, local VM
        // harness) passes an explicit value.
        $this->allowPrivateTargets = $allowPrivateTargets
            ?? (bool) config('marketplace.image.allow_private_hosts', false);
    }

    public static function make(): self
    {
        return new self((bool) config('marketplace.image.allow_private_hosts', false));
    }

    /**
     * Cache the offer's current `image_url`. Returns the resulting state.
     *
     * @return array{state: string, path: string|null, error: string|null}
     */
    public function refresh(SupplyOffer $offer): array
    {
        $url = $offer->image_url;

        if (! $url) {
            $offer->forceFill(['image_state' => States::IMAGE_NONE, 'image_asset_path' => null])->save();

            return ['state' => States::IMAGE_NONE, 'path' => null, 'error' => null];
        }

        $offer->forceFill(['image_state' => States::IMAGE_PENDING])->save();

        try {
            $bytes = $this->download($url);
            $extension = $this->extensionFor($bytes);
            $path = self::DISK_DIR.'/'.$offer->public_id.'.'.$extension;

            Storage::disk('local')->put($path, $bytes);

            $offer->forceFill([
                'image_asset_path' => $path,
                'image_state' => States::IMAGE_READY,
                'image_updated_at' => now(),
            ])->save();

            return ['state' => States::IMAGE_READY, 'path' => $path, 'error' => null];
        } catch (Throwable $e) {
            // Keep the remote URL: the browser can still try it, and the UI shows
            // a placeholder if that also fails. Publishing is never blocked.
            $offer->forceFill([
                'image_asset_path' => null,
                'image_state' => States::IMAGE_DEGRADED,
                'image_updated_at' => now(),
            ])->save();

            return ['state' => States::IMAGE_DEGRADED, 'path' => null, 'error' => $e->getMessage()];
        }
    }

    public function deleteCached(SupplyOffer $offer): void
    {
        if ($offer->image_asset_path && Storage::disk('local')->exists($offer->image_asset_path)) {
            Storage::disk('local')->delete($offer->image_asset_path);
        }
    }

    /** Absolute URL the SPA should use, preferring the portal-hosted copy. */
    public function displayUrl(SupplyOffer $offer): ?string
    {
        if ($offer->image_state === States::IMAGE_READY && $offer->image_asset_path) {
            return url('/api/marketplace/offer-images/'.$offer->public_id);
        }

        return $offer->image_url ?: null;
    }

    /**
     * @throws \RuntimeException when the target or payload is unacceptable
     */
    public function download(string $url): string
    {
        $this->assertSafeUrl($url);

        $response = Http::withOptions([
            'allow_redirects' => ['max' => 2, 'strict' => true, 'referer' => false, 'protocols' => ['http', 'https']],
            'connect_timeout' => self::CONNECT_TIMEOUT,
            'timeout' => self::READ_TIMEOUT,
        ])->withHeaders(['Accept' => 'image/*'])->get($url);

        if (! $response->successful()) {
            throw new \RuntimeException('Image host returned HTTP '.$response->status().'.');
        }

        $declared = strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0]));

        if ($declared !== '' && ! isset(self::ALLOWED_MIME[$declared])) {
            throw new \RuntimeException('Unsupported image content type: '.$declared);
        }

        $bytes = $response->body();

        if ($bytes === '') {
            throw new \RuntimeException('Image response was empty.');
        }

        if (strlen($bytes) > self::MAX_BYTES) {
            throw new \RuntimeException('Image exceeds the 5 MB limit.');
        }

        // Trust the bytes, not the header.
        $this->extensionFor($bytes);

        return $bytes;
    }

    /** @throws \RuntimeException */
    public function extensionFor(string $bytes): string
    {
        $info = @getimagesizefromstring($bytes);

        if ($info === false || empty($info['mime'])) {
            throw new \RuntimeException('Downloaded file is not a readable image.');
        }

        $mime = strtolower($info['mime']);

        if (! isset(self::ALLOWED_MIME[$mime])) {
            throw new \RuntimeException('Unsupported image format: '.$mime);
        }

        return self::ALLOWED_MIME[$mime];
    }

    /** Reject non-HTTP schemes, credentials in the URL, and internal targets. */
    public function assertSafeUrl(string $url): void
    {
        $parts = parse_url($url);

        if (! $parts || empty($parts['host'])) {
            throw new \RuntimeException('Malformed image URL.');
        }

        $scheme = strtolower($parts['scheme'] ?? '');

        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new \RuntimeException('Image URL must use http or https.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new \RuntimeException('Image URL must not contain credentials.');
        }

        if ($this->allowPrivateTargets) {
            return;
        }

        $host = strtolower(trim($parts['host'], '[]'));

        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.internal')) {
            throw new \RuntimeException('Refusing to fetch from an internal host.');
        }

        $ips = [];

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips[] = $host;
        } else {
            // Resolve once so a hostname pointing at a private address is also caught.
            $resolved = @gethostbynamel($host);
            if (is_array($resolved)) {
                $ips = $resolved;
            }
        }

        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new \RuntimeException('Refusing to fetch an image from a private address.');
            }
        }
    }
}
