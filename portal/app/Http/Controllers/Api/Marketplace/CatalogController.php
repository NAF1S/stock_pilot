<?php

namespace App\Http\Controllers\Api\Marketplace;

use App\Http\Controllers\Controller;
use App\Marketplace\States;
use App\Models\Marketplace\SupplyOffer;
use App\Services\Marketplace\MarketplacePartyContext;
use App\Services\Marketplace\OfferAvailability;
use App\Services\Marketplace\OfferImageService;
use App\Marketplace\WhatsAppLink;
use App\Models\Item;
use App\Models\Organization;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Buyer-facing discovery: the catalogue and the supplier directory.
 *
 * Only allowlisted fields leave this controller. Seller costs, recipes, private
 * balances, Woo credentials and internal IDs are never serialized.
 */
class CatalogController extends Controller
{
    public function __construct(
        private MarketplacePartyContext $parties,
        private OfferAvailability $availability,
        private OfferImageService $images,
    ) {}

    public function offers(Request $request): JsonResponse
    {
        $orgId = (int) $request->user()->organization_id;

        $query = $this->parties->discoverableOfferQuery($orgId);

        if ($request->filled('search')) {
            $term = '%'.$request->string('search')->toString().'%';
            $query->where(fn ($q) => $q->where('title', 'like', $term)->orWhere('description', 'like', $term));
        }

        if ($request->filled('seller')) {
            $query->where('seller_organization_id', (int) $request->integer('seller'));
        }

        if ($request->filled('currency')) {
            $query->where('currency', strtoupper($request->string('currency')->toString()));
        }

        if ($request->filled('max_price')) {
            $query->where('unit_price', '<=', (float) $request->input('max_price'));
        }

        if ($request->filled('max_lead_time')) {
            $query->where('lead_time_days', '<=', (int) $request->integer('max_lead_time'));
        }

        if ($request->boolean('favorites_only')) {
            $favorites = \App\Models\Marketplace\ReplenishmentRule::where('organization_id', $orgId)
                ->get()
                ->flatMap(fn ($r) => $r->supplier_ids ?? [])
                ->map(fn ($v) => (int) $v)
                ->unique()
                ->all();
            $query->whereIn('seller_organization_id', $favorites ?: [0]);
        }

        $page = $query->orderByDesc('published_at')->orderByDesc('id')
            ->paginate((int) $request->input('per_page', 20));

        $sellers = Organization::whereIn('id', $page->getCollection()->pluck('seller_organization_id')->unique())
            ->get()
            ->keyBy('id');

        $page->getCollection()->transform(fn (SupplyOffer $offer) => $this->payload($offer, $sellers->get($offer->seller_organization_id), $orgId));

        return response()->json($page);
    }

    public function offer(Request $request, string $publicId): JsonResponse
    {
        $orgId = (int) $request->user()->organization_id;
        $offer = $this->parties->discoverableOffer($publicId, $orgId);
        $seller = Organization::find($offer->seller_organization_id);

        return response()->json([
            'offer' => $this->payload($offer, $seller, $orgId, true),
            'supplier' => $this->supplierPayload($seller, $offer, $orgId),
        ]);
    }

    public function suppliers(Request $request): JsonResponse
    {
        $orgId = (int) $request->user()->organization_id;

        $sellerIds = $this->parties->discoverableOfferQuery($orgId)
            ->distinct()
            ->pluck('seller_organization_id');

        $query = Organization::whereIn('id', $sellerIds)->where('is_qa', false);

        if ($request->filled('search')) {
            $term = '%'.$request->string('search')->toString().'%';
            $query->where('name', 'like', $term);
        }

        $page = $query->orderBy('name')->paginate((int) $request->input('per_page', 20));

        $profiles = \App\Models\Marketplace\SupplierProfile::whereIn('organization_id', $page->getCollection()->pluck('id'))
            ->get()
            ->keyBy('organization_id');

        $offerCounts = SupplyOffer::whereIn('seller_organization_id', $page->getCollection()->pluck('id'))
            ->where('state', States::OFFER_PUBLISHED)
            ->selectRaw('seller_organization_id, COUNT(*) as cnt')
            ->groupBy('seller_organization_id')
            ->pluck('cnt', 'seller_organization_id');

        $page->getCollection()->transform(fn (Organization $org) => [
            'id' => $org->id,
            'name' => $org->name,
            'name_initials' => $this->initials($org->name),
            'logo_url' => $profiles->get($org->id)?->logo_url,
            'tagline' => $profiles->get($org->id)?->tagline,
            'offer_count' => (int) ($offerCounts[$org->id] ?? 0),
            'rating_average' => $profiles->get($org->id)?->rating_average,
            'rating_count' => (int) ($profiles->get($org->id)?->rating_count ?? 0),
            'on_time_rate' => $profiles->get($org->id)?->on_time_rate,
            'fill_rate' => $profiles->get($org->id)?->fill_rate,
            'completed_order_count' => (int) ($profiles->get($org->id)?->completed_order_count ?? 0),
            'whatsapp_public' => $org->sharesWhatsAppPublicly(),
        ]);

        return response()->json($page);
    }

    public function supplier(Request $request, int $organizationId): JsonResponse
    {
        $orgId = (int) $request->user()->organization_id;
        $seller = Organization::findOrFail($organizationId);

        // Only suppliers with at least one discoverable offer are visible.
        $hasOffer = $this->parties->discoverableOfferQuery($orgId)
            ->where('seller_organization_id', $organizationId)
            ->exists();

        abort_unless($hasOffer, 404);

        $profile = \App\Models\Marketplace\SupplierProfile::where('organization_id', $organizationId)->first();
        $offers = $this->parties->discoverableOfferQuery($orgId)
            ->where('seller_organization_id', $organizationId)
            ->orderByDesc('published_at')
            ->get();

        return response()->json([
            'supplier' => $this->supplierPayload($seller, $offers->first(), $orgId) + [
                'about' => $profile?->about,
                'service_regions' => $profile?->service_regions,
                'fulfillment_policy' => $profile?->fulfillment_policy,
            ],
            'offers' => $offers->map(fn (SupplyOffer $o) => $this->payload($o, $seller, $orgId))->values(),
        ]);
    }

    /** Serve the cached image. Tenant-scoped, so it is not a public CDN. */
    public function image(Request $request, string $publicId)
    {
        $orgId = (int) $request->user()->organization_id;
        $offer = SupplyOffer::where('public_id', $publicId)->firstOrFail();

        $isSeller = $offer->seller_organization_id === $orgId;

        if (! $isSeller) {
            // Buyers may only load images for offers they can actually discover.
            $this->parties->discoverableOffer($publicId, $orgId);
        }

        abort_unless($offer->image_state === States::IMAGE_READY && $offer->image_asset_path, 404);

        $path = storage_path('app/'.$offer->image_asset_path);
        abort_unless(is_file($path), 404);

        return response()->file($path, ['Cache-Control' => 'private, max-age=3600']);
    }

    /** Record that a buyer opened the WhatsApp chat. No message content. */
    public function contactClick(Request $request, string $publicId): JsonResponse
    {
        $orgId = (int) $request->user()->organization_id;
        $offer = $this->parties->discoverableOffer($publicId, $orgId);

        \App\Services\Marketplace\SupplyEventWriter::record(null, [
            'action' => 'whatsapp_click',
            'actor_kind' => 'user',
            'acting_org' => $orgId,
            'counterparty' => $offer->seller_organization_id,
            'offer_id' => $offer->id,
        ]);

        return response()->json(['link' => $this->whatsAppLink($request, $offer)]);
    }

    private function whatsAppLink(Request $request, SupplyOffer $offer): ?string
    {
        $seller = Organization::find($offer->seller_organization_id);
        $buyer = Organization::find((int) $request->user()->organization_id);

        if (! $seller || ! $buyer || ! $seller->sharesWhatsAppPublicly()) {
            return null;
        }

        return WhatsAppLink::forOffer(
            $seller->whatsApp(),
            $seller->name,
            $buyer->name,
            $offer->title,
            $this->offerUrl($offer),
        );
    }

    /** Canonical, absolute buyer-facing URL for an offer. */
    private function offerUrl(SupplyOffer $offer): string
    {
        return rtrim((string) config('app.url'), '/').'/app/sourcing?offer='.$offer->public_id;
    }

    private function payload(SupplyOffer $offer, ?Organization $seller, int $viewerOrgId, bool $detail = false): array
    {
        $source = $this->resolveSource($offer);
        $available = $source ? $this->availability->forSource($offer->source_type, $source) : 0.0;

        return [
            'public_id' => $offer->public_id,
            'title' => $offer->title,
            'description' => $detail ? $offer->description : null,
            'image_url' => $this->images->displayUrl($offer),
            'image_state' => $offer->image_state,
            'seller_organization_id' => $offer->seller_organization_id,
            'seller_name' => $seller?->name,
            'seller_initials' => $seller ? $this->initials($seller->name) : null,
            'unit' => $offer->unit,
            'currency' => $offer->currency,
            'unit_price' => (float) $offer->unit_price,
            'min_order_qty' => (float) $offer->min_order_qty,
            'order_multiple' => (float) $offer->order_multiple,
            'max_order_qty' => $offer->max_order_qty !== null ? (float) $offer->max_order_qty : null,
            'lead_time_days' => (int) $offer->lead_time_days,
            'shipping_charge' => (float) $offer->shipping_charge,
            'shipping_note' => $offer->shipping_note,
            'availability' => $this->availability->describe($available, $offer->availability_visibility, $offer->availability_cap),
            'is_own' => $offer->seller_organization_id === $viewerOrgId,
            'whatsapp_link' => $detail ? $this->whatsAppLink(request(), $offer) : null,
        ];
    }

    private function supplierPayload(?Organization $seller, ?SupplyOffer $offer, int $viewerOrgId): array
    {
        if (! $seller) {
            return [];
        }

        $profile = \App\Models\Marketplace\SupplierProfile::where('organization_id', $seller->id)->first();

        return [
            'organization_id' => $seller->id,
            'name' => $seller->name,
            'initials' => $this->initials($seller->name),
            'logo_url' => $profile?->logo_url,
            'tagline' => $profile?->tagline,
            'rating_average' => $profile?->rating_average,
            'rating_count' => (int) ($profile?->rating_count ?? 0),
            'on_time_rate' => $profile?->on_time_rate,
            'fill_rate' => $profile?->fill_rate,
            'completed_order_count' => (int) ($profile?->completed_order_count ?? 0),
            'whatsapp_link' => $offer ? $this->whatsAppLink(request(), $offer) : null,
            'whatsapp_number' => $seller->sharesWhatsAppPublicly() ? $seller->whatsApp()?->display() : null,
        ];
    }

    private function resolveSource(SupplyOffer $offer): Item|Product|null
    {
        return $offer->source_type === 'product'
            ? Product::withoutGlobalScope('organization')->where('organization_id', $offer->seller_organization_id)->find($offer->source_id)
            : Item::withoutGlobalScope('organization')->where('organization_id', $offer->seller_organization_id)->find($offer->source_id);
    }

    private function initials(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];

        return strtoupper(substr(($parts[0] ?? '?'), 0, 1).substr($parts[1] ?? '', 0, 1));
    }
}
