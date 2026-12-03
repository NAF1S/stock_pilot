<?php

namespace App\Http\Controllers\Api\Marketplace;

use App\Http\Controllers\Controller;
use App\Marketplace\States;
use App\Models\Item;
use App\Models\Marketplace\SupplyOrder;
use App\Models\Marketplace\SupplyOrderLine;
use App\Models\Organization;
use App\Models\Product;
use App\Services\Marketplace\MarketplacePartyContext;
use App\Services\Marketplace\SupplyOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Seller side of a supply order: see inbound requests and fulfil them.
 */
class SaleController extends Controller
{
    public function __construct(
        private MarketplacePartyContext $parties,
        private SupplyOrderService $orders,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $orgId = (int) $request->user()->organization_id;

        $query = SupplyOrder::where('seller_organization_id', $orgId);

        if ($request->filled('state')) {
            $query->where('state', $request->string('state')->toString());
        }

        if ($request->boolean('needs_action')) {
            $query->whereIn('state', [States::ORDER_REQUESTED, States::ORDER_RESERVED, States::ORDER_PARTIALLY_SHIPPED]);
        }

        $page = $query->orderByDesc('created_at')->paginate((int) $request->input('per_page', 20));
        $page->getCollection()->transform(fn (SupplyOrder $o) => $this->summary($o));

        return response()->json($page);
    }

    public function show(Request $request, string $publicId): JsonResponse
    {
        $order = $this->parties->orderFor($request->user(), $publicId);
        $this->parties->requireSide($order, (int) $request->user()->organization_id, 'seller');

        $order->load(['lines', 'shipments.lines', 'events']);
        $buyer = Organization::find($order->buyer_organization_id);

        return response()->json([
            'order' => $this->summary($order) + ['buyer_name' => $buyer?->name],
            'lines' => $order->lines->map(fn (SupplyOrderLine $l) => [
                'id' => $l->id,
                'title' => $l->title_snapshot,
                'image_url' => $l->image_snapshot,
                'unit' => $l->unit_snapshot,
                'requested_qty' => (float) $l->requested_qty,
                'countered_qty' => $l->countered_qty !== null ? (float) $l->countered_qty : null,
                'accepted_qty' => $l->accepted_qty !== null ? (float) $l->accepted_qty : null,
                'shipped_qty' => (float) $l->shipped_qty,
                'remaining_to_ship' => $l->remainingToShip(),
                'unit_price' => (float) $l->unit_price,
                'line_total' => (float) $l->line_total,
            ]),
            'shipments' => $order->shipments->map(fn ($s) => [
                'public_id' => $s->public_id,
                'carrier' => $s->carrier,
                'tracking_number' => $s->tracking_number,
                'shipped_on' => $s->shipped_on,
            ]),
            'events' => $order->events->map(fn ($e) => [
                'action' => $e->action,
                'actor_kind' => $e->actor_kind,
                'occurred_at' => $e->occurred_at,
            ]),
        ]);
    }

    public function accept(Request $request, string $publicId): JsonResponse
    {
        $order = $this->parties->orderFor($request->user(), $publicId);
        $updated = $this->orders->accept($request->user(), $order);

        return response()->json(['order' => $this->summary($updated)]);
    }

    public function counter(Request $request, string $publicId): JsonResponse
    {
        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:1000'],
            'promised_delivery_date' => ['nullable', 'date'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.quantity' => ['nullable', 'numeric', 'min:0.0001'],
            'lines.*.unit_price' => ['nullable', 'numeric', 'min:0.0001'],
        ]);

        $order = $this->parties->orderFor($request->user(), $publicId);
        $updated = $this->orders->counter($request->user(), $order, $data);

        return response()->json(['order' => $this->summary($updated)]);
    }

    public function decline(Request $request, string $publicId): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        $order = $this->parties->orderFor($request->user(), $publicId);
        $updated = $this->orders->decline($request->user(), $order, $data['reason'] ?? null);

        return response()->json(['order' => $this->summary($updated)]);
    }

    public function cancel(Request $request, string $publicId): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        $order = $this->parties->orderFor($request->user(), $publicId);
        $updated = $this->orders->cancel($request->user(), $order, $data['reason'] ?? null);

        return response()->json(['order' => $this->summary($updated)]);
    }

    public function ship(Request $request, string $publicId): JsonResponse
    {
        $data = $request->validate([
            'reference' => ['nullable', 'string', 'max:64'],
            'carrier' => ['nullable', 'string', 'max:64'],
            'tracking_number' => ['nullable', 'string', 'max:128'],
            'shipped_on' => ['nullable', 'date'],
            'promised_on' => ['nullable', 'date'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*' => ['numeric', 'min:0'],
        ]);

        $order = $this->parties->orderFor($request->user(), $publicId);
        $updated = $this->orders->ship($request->user(), $order, $data);

        return response()->json([
            'order' => $this->summary($updated),
            'lines' => $updated->lines()->get()->map(fn (SupplyOrderLine $l) => [
                'id' => $l->id,
                'shipped_qty' => (float) $l->shipped_qty,
                'remaining_to_ship' => $l->remainingToShip(),
            ]),
        ]);
    }

    /** What this seller can physically ship right now, per line. */
    public function availability(Request $request, string $publicId): JsonResponse
    {
        $order = $this->parties->orderFor($request->user(), $publicId);
        $this->parties->requireSide($order, (int) $request->user()->organization_id, 'seller');

        $rows = $order->lines()->with('offer')->get()->map(function (SupplyOrderLine $line) {
            $offer = $line->offer;
            $available = 0.0;

            if ($offer) {
                $source = $offer->source_type === 'product'
                    ? Product::where('organization_id', $offer->seller_organization_id)->find($offer->source_id)
                    : Item::where('organization_id', $offer->seller_organization_id)->find($offer->source_id);

                if ($source) {
                    $available = $offer->source_type === 'product'
                        ? (float) app(\App\Services\ComboStock::class)->effectiveAvailable($source)
                        : (float) $source->available;
                }
            }

            return [
                'line_id' => $line->id,
                'title' => $line->title_snapshot,
                'accepted_qty' => (float) ($line->accepted_qty ?? 0),
                'remaining_to_ship' => $line->remainingToShip(),
                'available_now' => round(max(0.0, $available), 4),
            ];
        });

        return response()->json(['lines' => $rows]);
    }

    private function summary(SupplyOrder $order): array
    {
        return [
            'public_id' => $order->public_id,
            'reference' => $order->reference,
            'state' => $order->state,
            'payment_state' => $order->payment_state,
            'receipt_state' => $order->receipt_state,
            'currency' => $order->currency,
            'total' => (float) $order->total,
            'seller_name' => Organization::find($order->seller_organization_id)?->name,
            'promised_delivery_date' => $order->promised_delivery_date,
            'created_at' => $order->created_at,
            'can_accept' => in_array($order->state, [States::ORDER_REQUESTED, States::ORDER_COUNTERED], true),
            'can_counter' => $order->state === States::ORDER_REQUESTED,
            'can_decline' => in_array($order->state, [States::ORDER_REQUESTED, States::ORDER_COUNTERED], true),
            'can_ship' => in_array($order->state, [States::ORDER_RESERVED, States::ORDER_PARTIALLY_SHIPPED], true),
            'can_cancel' => in_array($order->state, [States::ORDER_REQUESTED, States::ORDER_COUNTERED, States::ORDER_ACCEPTED, States::ORDER_RESERVED], true),
        ];
    }
}
