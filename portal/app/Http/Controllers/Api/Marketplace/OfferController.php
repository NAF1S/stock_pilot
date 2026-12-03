<?php

namespace App\Http\Controllers\Api\Marketplace;

use App\Http\Controllers\Controller;
use App\Marketplace\States;
use App\Models\Item;
use App\Models\Marketplace\SupplierProfile;
use App\Models\Marketplace\SupplyOffer;
use App\Models\Organization;
use App\Models\Product;
use App\Services\Marketplace\OfferAvailability;
use App\Services\Marketplace\OfferImageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Seller side: the supplier profile and its supply offers.
 *
 * Nationally scoped by `seller_organization_id` — the seller can only ever see
 * and edit their own listings.
 */
class OfferController extends Controller
{
    public function __construct(
        private OfferAvailability $availability,
        private OfferImageService $images,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $orgId = (int) $request->user()->organization_id;

        $query = SupplyOffer::where('seller_organization_id', $orgId);

        if ($request->filled('state')) {
            $query->where('state', $request->string('state')->toString());
        }

        $page = $query->orderByDesc('created_at')->paginate((int) $request->input('per_page', 20));
        $page->getCollection()->transform(fn (SupplyOffer $o) => $this->payload($o));

        return response()->json($page);
    }

    /** Inventory the seller could list: active, not discontinued, not already listed. */
    public function listable(Request $request): JsonResponse
    {
        $orgId = (int) $request->user()->organization_id;

        $listed = SupplyOffer::where('seller_organization_id', $orgId)
            ->get()
            ->mapWithKeys(fn ($o) => [$o->source_type.':'.$o->source_id => $o->public_id]);

        $products = Product::where('organization_id', $orgId)
            ->where('is_active', true)->where('is_discontinued', false)
            ->orderBy('name')->limit(300)->get()
            ->map(fn (Product $p) => [
                'type' => 'product',
                'id' => $p->id,
                'name' => $p->name,
                'sku' => $p->sku,
                'unit' => 'pcs',
                'image_url' => $p->image_url,
                'available' => round((float) $this->availability->forSource('product', $p), 4),
                // WooCommerce's catalogue figure is a SNAPSHOT, not the portal's
                // physical stock. Expose it so the wizard can warn a seller whose
                // store reports units while their portal balance is still zero.
                'woo_stock_quantity' => $p->stock_quantity !== null ? (float) $p->stock_quantity : null,
                'stock_needs_review' => $p->source === 'woo'
                    && (float) $p->quantity_on_hand === 0.0
                    && $p->stock_quantity !== null
                    && (float) $p->stock_quantity > 0,
                'cost' => $p->cost !== null ? (float) $p->cost : null,
                'offer_public_id' => $listed['product:'.$p->id] ?? null,
            ]);

        $items = Item::where('organization_id', $orgId)
            ->where('is_active', true)->where('is_discontinued', false)
            ->orderBy('name')->limit(300)->get()
            ->map(fn (Item $i) => [
                'type' => 'item',
                'id' => $i->id,
                'name' => $i->name,
                'sku' => $i->sku,
                'unit' => $i->unit,
                'image_url' => $i->image_url,
                'available' => round((float) $i->available, 4),
                'cost' => (float) $i->cost_price,
                'offer_public_id' => $listed['item:'.$i->id] ?? null,
            ]);

        return response()->json([
            'products' => $products,
            'items' => $items,
            'currency' => Organization::find($orgId)?->currency ?? 'BDT',
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $orgId = (int) $request->user()->organization_id;

        $data = $request->validate([
            'source_type' => ['required', Rule::in(['product', 'item'])],
            'source_id' => ['required', 'integer', 'min:1'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'image_url' => ['nullable', 'url', 'max:2048'],
            'unit' => ['required', 'string', 'max:32'],
            'currency' => ['required', 'string', 'size:3'],
            'unit_price' => ['required', 'numeric', 'min:0.01'],
            'min_order_qty' => ['required', 'numeric', 'min:1'],
            'order_multiple' => ['required', 'numeric', 'min:1'],
            'max_order_qty' => ['nullable', 'numeric', 'min:1'],
            'lead_time_days' => ['required', 'integer', 'min:0', 'max:365'],
            'shipping_charge' => ['nullable', 'numeric', 'min:0'],
            'shipping_note' => ['nullable', 'string', 'max:255'],
            'service_regions' => ['nullable', 'array'],
            'availability_visibility' => ['required', Rule::in([States::AVAILABILITY_HIDDEN, States::AVAILABILITY_IN_STOCK, States::AVAILABILITY_RANGE, States::AVAILABILITY_EXACT])],
            'availability_cap' => ['nullable', 'numeric', 'min:0'],
        ]);

        $this->assertOwnsSource($orgId, $data['source_type'], (int) $data['source_id']);

        $exists = SupplyOffer::where('seller_organization_id', $orgId)
            ->where('source_type', $data['source_type'])
            ->where('source_id', $data['source_id'])
            ->exists();

        if ($exists) {
            abort(422, 'This inventory item already has a supply offer.');
        }

        $data['seller_organization_id'] = $orgId;
        $data['currency'] = strtoupper($data['currency']);
        $data['availability_cap'] = $data['availability_cap'] ?? null;

        // Default the image from the seller's own inventory when not provided.
        if (empty($data['image_url'])) {
            $data['image_url'] = $this->sourceImage($orgId, $data['source_type'], (int) $data['source_id']);
        }

        $offer = SupplyOffer::create($data + ['state' => States::OFFER_DRAFT]);

        if ($offer->image_url) {
            $this->images->refresh($offer);
        }

        return response()->json(['offer' => $this->payload($offer->fresh())], 201);
    }

    public function update(Request $request, string $publicId): JsonResponse
    {
        $orgId = (int) $request->user()->organization_id;
        $offer = $this->ownOffer($orgId, $publicId);

        $data = $request->validate([
            'title' => ['sometimes', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'image_url' => ['sometimes', 'nullable', 'url', 'max:2048'],
            'unit' => ['sometimes', 'string', 'max:32'],
            'unit_price' => ['sometimes', 'numeric', 'min:0.01'],
            'min_order_qty' => ['sometimes', 'numeric', 'min:1'],
            'order_multiple' => ['sometimes', 'numeric', 'min:1'],
            'max_order_qty' => ['sometimes', 'nullable', 'numeric', 'min:1'],
            'lead_time_days' => ['sometimes', 'integer', 'min:0', 'max:365'],
            'shipping_charge' => ['sometimes', 'numeric', 'min:0'],
            'shipping_note' => ['sometimes', 'nullable', 'string', 'max:255'],
            'service_regions' => ['sometimes', 'nullable', 'array'],
            'availability_visibility' => ['sometimes', Rule::in([States::AVAILABILITY_HIDDEN, States::AVAILABILITY_IN_STOCK, States::AVAILABILITY_RANGE, States::AVAILABILITY_EXACT])],
            'availability_cap' => ['sometimes', 'nullable', 'numeric', 'min:0'],
        ]);

        $imageChanged = array_key_exists('image_url', $data) && $data['image_url'] !== $offer->image_url;

        $offer->fill($data)->save();

        if ($imageChanged) {
            $this->images->refresh($offer->fresh());
        }

        return response()->json(['offer' => $this->payload($offer->fresh())]);
    }

    public function publish(Request $request, string $publicId): JsonResponse
    {
        $orgId = (int) $request->user()->organization_id;
        $offer = $this->ownOffer($orgId, $publicId);

        $this->assertOwnsSource($orgId, $offer->source_type, (int) $offer->source_id);

        if ($offer->unit_price <= 0) {
            abort(422, 'Set a wholesale unit price before publishing.');
        }

        $offer->forceFill([
            'state' => States::OFFER_PUBLISHED,
            'published_at' => $offer->published_at ?? now(),
        ])->save();

        // Ensure the catalogue has a usable image; failure keeps a placeholder.
        if ($offer->image_url && $offer->image_state !== States::IMAGE_READY) {
            $this->images->refresh($offer->fresh());
        }

        $profile = SupplierProfile::firstOrCreate(
            ['organization_id' => $orgId],
            ['state' => States::PROFILE_PUBLISHED, 'display_name' => Organization::find($orgId)?->name],
        );

        if ($profile->state === States::PROFILE_DRAFT) {
            $profile->forceFill(['state' => States::PROFILE_PUBLISHED])->save();
        }

        \App\Services\Marketplace\SupplyEventWriter::record(null, [
            'action' => 'offer_published',
            'actor_kind' => 'user',
            'acting_org' => $orgId,
            'offer_id' => $offer->id,
        ]);

        return response()->json(['offer' => $this->payload($offer->fresh())]);
    }

    public function pause(Request $request, string $publicId): JsonResponse
    {
        $orgId = (int) $request->user()->organization_id;
        $offer = $this->ownOffer($orgId, $publicId);

        $offer->forceFill(['state' => $offer->state === States::OFFER_PAUSED ? States::OFFER_PUBLISHED : States::OFFER_PAUSED])->save();

        return response()->json(['offer' => $this->payload($offer->fresh())]);
    }

    public function archive(Request $request, string $publicId): JsonResponse
    {
        $orgId = (int) $request->user()->organization_id;
        $offer = $this->ownOffer($orgId, $publicId);

        $offer->forceFill(['state' => States::OFFER_ARCHIVED])->save();

        return response()->json(['offer' => $this->payload($offer->fresh())]);
    }

    /** Re-fetch the source image (Woo may have changed the featured image). */
    public function refreshImage(Request $request, string $publicId): JsonResponse
    {
        $orgId = (int) $request->user()->organization_id;
        $offer = $this->ownOffer($orgId, $publicId);

        if (! $offer->image_url) {
            $offer->forceFill(['image_url' => $this->sourceImage($orgId, $offer->source_type, (int) $offer->source_id)])->save();
        }

        $result = $this->images->refresh($offer->fresh());

        return response()->json([
            'offer' => $this->payload($offer->fresh()),
            'image' => $result,
        ]);
    }

    public function profile(Request $request): JsonResponse
    {
        $orgId = (int) $request->user()->organization_id;
        $org = Organization::findOrFail($orgId);
        $profile = SupplierProfile::firstOrCreate(['organization_id' => $orgId], ['state' => States::PROFILE_DRAFT]);

        return response()->json([
            'profile' => $this->profilePayload($profile, $org),
            'organization' => [
                'name' => $org->name,
                'whatsapp_number' => $org->whatsapp_number,
                'whatsapp_visibility' => $org->whatsapp_visibility,
            ],
        ]);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $orgId = (int) $request->user()->organization_id;

        $data = $request->validate([
            'display_name' => ['nullable', 'string', 'max:255'],
            'tagline' => ['nullable', 'string', 'max:160'],
            'about' => ['nullable', 'string', 'max:2000'],
            'logo_url' => ['nullable', 'url', 'max:2048'],
            'service_regions' => ['nullable', 'array'],
            'fulfillment_policy' => ['nullable', 'string', 'max:2000'],
            'whatsapp_number' => ['nullable', 'string', 'max:24'],
            'whatsapp_visibility' => ['nullable', Rule::in(States::WHATSAPP_VISIBILITIES)],
        ]);

        $org = Organization::findOrFail($orgId);

        if (array_key_exists('whatsapp_number', $data)) {
            try {
                $number = \App\Marketplace\WhatsAppNumber::fromInput($data['whatsapp_number']);
                $org->forceFill(['whatsapp_number' => $number?->digits])->save();
            } catch (\InvalidArgumentException $e) {
                abort(422, $e->getMessage());
            }
        }

        if (! empty($data['whatsapp_visibility'])) {
            $org->forceFill(['whatsapp_visibility' => $data['whatsapp_visibility']])->save();
        }

        $profile = SupplierProfile::firstOrCreate(['organization_id' => $orgId], ['state' => States::PROFILE_DRAFT]);
        $profile->fill(collect($data)->except(['whatsapp_number', 'whatsapp_visibility'])->all())->save();

        return response()->json(['profile' => $this->profilePayload($profile->fresh(), $org->fresh())]);
    }

    private function ownOffer(int $orgId, string $publicId): SupplyOffer
    {
        $offer = SupplyOffer::where('public_id', $publicId)->where('seller_organization_id', $orgId)->first();

        abort_unless($offer, 404);

        return $offer;
    }

    private function assertOwnsSource(int $orgId, string $type, int $id): void
    {
        $model = $type === 'product'
            ? Product::where('organization_id', $orgId)->find($id)
            : Item::where('organization_id', $orgId)->find($id);

        if (! $model) {
            abort(422, 'You can only list inventory that belongs to your organization.');
        }

        if (! $model->is_active || $model->is_discontinued) {
            abort(422, 'This inventory item is inactive or discontinued and cannot be listed.');
        }
    }

    private function sourceImage(int $orgId, string $type, int $id): ?string
    {
        return $type === 'product'
            ? Product::where('organization_id', $orgId)->find($id)?->image_url
            : Item::where('organization_id', $orgId)->find($id)?->image_url;
    }

    private function profilePayload(SupplierProfile $profile, Organization $org): array
    {
        return [
            'display_name' => $profile->display_name ?? $org->name,
            'tagline' => $profile->tagline,
            'about' => $profile->about,
            'logo_url' => $profile->logo_url,
            'service_regions' => $profile->service_regions,
            'fulfillment_policy' => $profile->fulfillment_policy,
            'state' => $profile->state,
            'rating_average' => $profile->rating_average,
            'rating_count' => (int) $profile->rating_count,
            'on_time_rate' => $profile->on_time_rate,
            'fill_rate' => $profile->fill_rate,
            'completed_order_count' => (int) $profile->completed_order_count,
        ];
    }

    private function payload(SupplyOffer $offer): array
    {
        $source = $offer->source_type === 'product'
            ? Product::where('organization_id', $offer->seller_organization_id)->find($offer->source_id)
            : Item::where('organization_id', $offer->seller_organization_id)->find($offer->source_id);

        $available = $source ? $this->availability->forSource($offer->source_type, $source) : 0.0;

        return [
            'public_id' => $offer->public_id,
            'source_type' => $offer->source_type,
            'source_id' => $offer->source_id,
            'source_name' => $source?->name,
            'title' => $offer->title,
            'description' => $offer->description,
            'image_url' => $this->images->displayUrl($offer),
            'image_state' => $offer->image_state,
            'unit' => $offer->unit,
            'currency' => $offer->currency,
            'unit_price' => (float) $offer->unit_price,
            'min_order_qty' => (float) $offer->min_order_qty,
            'order_multiple' => (float) $offer->order_multiple,
            'max_order_qty' => $offer->max_order_qty !== null ? (float) $offer->max_order_qty : null,
            'lead_time_days' => (int) $offer->lead_time_days,
            'shipping_charge' => (float) $offer->shipping_charge,
            'availability_visibility' => $offer->availability_visibility,
            'availability_cap' => $offer->availability_cap,
            'available' => round($available, 4),
            'state' => $offer->state,
            'published_at' => $offer->published_at,
        ];
    }
}
