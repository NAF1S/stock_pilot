<?php

namespace App\Http\Controllers\Api\Marketplace;

use App\Http\Controllers\Controller;
use App\Marketplace\States;
use App\Models\Item;
use App\Models\Marketplace\GoodsReceipt;
use App\Models\Marketplace\SupplyOrder;
use App\Models\Marketplace\SupplyOrderLine;
use App\Models\Organization;
use App\Models\Product;
use App\Services\Marketplace\GoodsReceiptService;
use App\Services\Marketplace\MarketplacePartyContext;
use App\Services\Marketplace\SupplyOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Buyer side of a supply order: request, counter-accept, cancel, pay, receive.
 */
class PurchaseController extends Controller
{
    public function __construct(
        private MarketplacePartyContext $parties,
        private SupplyOrderService $orders,
        private GoodsReceiptService $receipts,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $orgId = (int) $request->user()->organization_id;

        $query = SupplyOrder::where('buyer_organization_id', $orgId);

        if ($request->filled('state')) {
            $query->where('state', $request->string('state')->toString());
        }

        if ($request->filled('search')) {
            $term = '%'.$request->string('search')->toString().'%';
            $query->where(fn ($q) => $q->where('reference', 'like', $term));
        }

        $page = $query->orderByDesc('created_at')->paginate((int) $request->input('per_page', 20));
        $page->getCollection()->transform(fn (SupplyOrder $o) => $this->summary($o, 'buyer'));

        return response()->json($page);
    }

    public function show(Request $request, string $publicId): JsonResponse
    {
        $order = $this->parties->orderFor($request->user(), $publicId);

        return response()->json($this->detail($order, 'buyer', (int) $request->user()->organization_id));
    }

    public function send(Request $request): JsonResponse
    {
        $orgId = (int) $request->user()->organization_id;

        $data = $request->validate([
            'offer_public_id' => ['required', 'string'],
            'qty' => ['required', 'numeric', 'min:0.0001'],
            'delivery_date' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:1000'],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
        ]);

        $offer = $this->parties->discoverableOffer($data['offer_public_id'], $orgId);

        $order = $this->orders->request($request->user(), $offer, [
            'qty' => $data['qty'],
            'delivery_date' => $data['delivery_date'] ?? null,
            'note' => $data['note'] ?? null,
            'idempotency_key' => $data['idempotency_key'] ?? null,
        ]);

        return response()->json(['order' => $this->summary($order, 'buyer')], 201);
    }

    public function acceptCounter(Request $request, string $publicId): JsonResponse
    {
        $order = $this->parties->orderFor($request->user(), $publicId);
        $updated = $this->orders->acceptCounter($request->user(), $order);

        return response()->json(['order' => $this->summary($updated, 'buyer')]);
    }

    public function cancel(Request $request, string $publicId): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        $order = $this->parties->orderFor($request->user(), $publicId);
        $updated = $this->orders->cancel($request->user(), $order, $data['reason'] ?? null);

        return response()->json(['order' => $this->summary($updated, 'buyer')]);
    }

    /** External payment is recorded, never processed. */
    public function payment(Request $request, string $publicId): JsonResponse
    {
        $data = $request->validate([
            'state' => ['required', 'in:pending,partial,paid,refunded'],
            'reference' => ['nullable', 'string', 'max:128'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $order = $this->parties->orderFor($request->user(), $publicId);
        $this->parties->requireSide($order, (int) $request->user()->organization_id, 'buyer');

        $before = $order->payment_state;
        $order->forceFill(['payment_state' => $data['state']])->save();

        \App\Services\Marketplace\SupplyEventWriter::record($order, [
            'action' => 'payment_recorded',
            'acting_org' => $order->buyer_organization_id,
            'before' => ['payment_state' => $before],
            'after' => ['payment_state' => $data['state'], 'reference' => $data['reference'] ?? null, 'note' => $data['note'] ?? null],
        ]);

        return response()->json(['order' => $this->summary($order->fresh(), 'buyer')]);
    }

    public function receive(Request $request, string $publicId): JsonResponse
    {
        $data = $request->validate([
            'reference' => ['nullable', 'string', 'max:64'],
            'note' => ['nullable', 'string', 'max:1000'],
            'shipment_id' => ['nullable', 'integer'],
            'received_at' => ['nullable', 'date'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.line_id' => ['required', 'integer'],
            'lines.*.target_type' => ['required', 'in:product,item'],
            'lines.*.target_id' => ['required', 'integer', 'min:1'],
            'lines.*.quantity' => ['required', 'numeric', 'min:0'],
            'lines.*.rejected_quantity' => ['nullable', 'numeric', 'min:0'],
            'lines.*.unit_cost' => ['nullable', 'numeric', 'min:0'],
            'lines.*.discrepancy_reason' => ['nullable', 'string', 'max:500'],
        ]);

        $order = $this->parties->orderFor($request->user(), $publicId);
        $receipt = $this->receipts->receive($request->user(), $order, $data);

        return response()->json([
            'receipt' => [
                'public_id' => $receipt->public_id,
                'reference' => $receipt->reference,
                'received_at' => $receipt->received_at,
                'lines' => $receipt->lines->map(fn ($l) => [
                    'supply_order_line_id' => $l->supply_order_line_id,
                    'target_type' => $l->target_type,
                    'target_id' => $l->target_id,
                    'quantity' => (float) $l->quantity,
                    'rejected_quantity' => (float) $l->rejected_quantity,
                    'movement_id' => $l->movement_id,
                ]),
            ],
            'order' => $this->summary($order->fresh(), 'buyer'),
        ], 201);
    }

    /** Receiving targets the buyer may choose from: only their own inventory. */
    public function targets(Request $request, string $publicId): JsonResponse
    {
        $order = $this->parties->orderFor($request->user(), $publicId);
        $orgId = (int) $order->buyer_organization_id;

        return response()->json([
            'products' => Product::where('organization_id', $orgId)->where('is_active', true)->orderBy('name')->limit(300)
                ->get(['id', 'name', 'sku'])
                ->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'sku' => $p->sku]),
            'items' => Item::where('organization_id', $orgId)->where('is_active', true)->orderBy('name')->limit(300)
                ->get(['id', 'name', 'sku', 'unit'])
                ->map(fn ($i) => ['id' => $i->id, 'name' => $i->name, 'sku' => $i->sku, 'unit' => $i->unit]),
            'lines' => $order->lines->map(fn (SupplyOrderLine $l) => [
                'id' => $l->id,
                'title' => $l->title_snapshot,
                'unit' => $l->unit_snapshot,
                'accepted_qty' => (float) ($l->accepted_qty ?? 0),
                'shipped_qty' => (float) $l->shipped_qty,
                'received_qty' => (float) $l->received_qty,
                'remaining' => $l->remainingToReceive(),
            ]),
        ]);
    }

    private function summary(SupplyOrder $order, string $side): array
    {
        $seller = Organization::find($order->seller_organization_id);
        $buyer = Organization::find($order->buyer_organization_id);

        return [
            'public_id' => $order->public_id,
            'reference' => $order->reference,
            'state' => $order->state,
            'payment_state' => $order->payment_state,
            'receipt_state' => $order->receipt_state,
            'currency' => $order->currency,
            'total' => (float) $order->total,
            'subtotal' => (float) $order->subtotal,
            'shipping_total' => (float) $order->shipping_total,
            'buyer_name' => $buyer?->name,
            'seller_name' => $seller?->name,
            'promised_delivery_date' => $order->promised_delivery_date,
            'created_at' => $order->created_at,
            'accepted_at' => $order->accepted_at,
            'line_count' => $order->lines()->count(),
            'can_cancel' => in_array($order->state, [States::ORDER_REQUESTED, States::ORDER_COUNTERED, States::ORDER_ACCEPTED, States::ORDER_RESERVED], true),
            'can_accept_counter' => $side === 'buyer' && $order->state === States::ORDER_COUNTERED,
            'can_receive' => $side === 'buyer' && in_array($order->state, [States::ORDER_PARTIALLY_SHIPPED, States::ORDER_SHIPPED], true),
        ];
    }

    private function detail(SupplyOrder $order, string $side, int $orgId): array
    {
        $order->load(['lines', 'shipments.lines', 'events']);

        $receipts = GoodsReceipt::where('supply_order_id', $order->id)->with('lines')->get();

        return [
            'order' => $this->summary($order, $side),
            'lines' => $order->lines->map(fn (SupplyOrderLine $l) => [
                'id' => $l->id,
                'title' => $l->title_snapshot,
                'image_url' => $l->image_snapshot,
                'unit' => $l->unit_snapshot,
                'requested_qty' => (float) $l->requested_qty,
                'countered_qty' => $l->countered_qty !== null ? (float) $l->countered_qty : null,
                'accepted_qty' => $l->accepted_qty !== null ? (float) $l->accepted_qty : null,
                'shipped_qty' => (float) $l->shipped_qty,
                'received_qty' => (float) $l->received_qty,
                'rejected_qty' => (float) $l->rejected_qty,
                'remaining_to_receive' => $l->remainingToReceive(),
                'unit_price' => (float) $l->unit_price,
                'line_total' => (float) $l->line_total,
            ]),
            'shipments' => $order->shipments->map(fn ($s) => [
                'public_id' => $s->public_id,
                'carrier' => $s->carrier,
                'tracking_number' => $s->tracking_number,
                'shipped_on' => $s->shipped_on,
                'lines' => $s->lines->map(fn ($l) => ['line_id' => $l->supply_order_line_id, 'quantity' => (float) $l->quantity]),
            ]),
            'receipts' => $receipts->map(fn ($r) => [
                'public_id' => $r->public_id,
                'received_at' => $r->received_at,
                'reference' => $r->reference,
            ]),
            'events' => $order->events->map(fn ($e) => [
                'action' => $e->action,
                'actor_kind' => $e->actor_kind,
                'state_to' => $e->state_to,
                'occurred_at' => $e->occurred_at,
                'acting_organization_id' => $e->acting_organization_id,
            ]),
            'buyer_organization_id' => $order->buyer_organization_id,
            'seller_organization_id' => $order->seller_organization_id,
            'viewer_side' => $order->sideFor($orgId),
        ];
    }
}
