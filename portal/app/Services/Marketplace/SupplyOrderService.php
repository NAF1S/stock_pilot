<?php

namespace App\Services\Marketplace;

use App\Marketplace\States;
use App\Models\Marketplace\SupplyOffer;
use App\Models\Marketplace\SupplyOrder;
use App\Models\Marketplace\SupplyOrderLine;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Buyer-side and seller-side actions on a supply order.
 *
 * Every method takes the acting side explicitly and re-checks it. The stock
 * effects live in MarketplaceInventoryService; this class owns the document,
 * the legal transitions, and the audit trail.
 */
class SupplyOrderService
{
    public function __construct(
        private SupplyOrderStateMachine $states,
        private MarketplaceInventoryService $inventory,
        private SupplierMetrics $metrics,
    ) {}

    /**
     * Create a request from an offer.
     *
     * A request changes nothing: no reservation, no stock. That only happens when
     * the buyer accepts final terms.
     *
     * @param  array{qty: float, delivery_date?: string|null, note?: string|null, idempotency_key?: string|null}  $data
     */
    public function request(User $buyer, SupplyOffer $offer, array $data): SupplyOrder
    {
        if ((int) $offer->seller_organization_id === (int) $buyer->organization_id) {
            abort(422, 'You cannot request supply from your own organization.');
        }

        if (! $offer->isPublished()) {
            abort(422, 'This offer is not currently available.');
        }

        $seller = Organization::find($offer->seller_organization_id);

        if (! $seller || ! $seller->isActive() || $seller->isQa()) {
            abort(422, 'This supplier is not currently accepting supply requests.');
        }

        $qty = $offer->clampToLimits($offer->roundToMultiple((float) $data['qty']));

        if ($qty <= 0) {
            abort(422, 'Enter a quantity greater than zero.');
        }

        $key = $data['idempotency_key'] ?? null;

        return DB::transaction(function () use ($buyer, $offer, $data, $qty, $key) {
            if ($key && $existing = SupplyOrder::where('idempotency_key', $key)->first()) {
                return $existing;
            }

            $subtotal = round($qty * (float) $offer->unit_price, 4);
            $shipping = (float) $offer->shipping_charge;

            $order = SupplyOrder::create([
                'buyer_organization_id' => $buyer->organization_id,
                'seller_organization_id' => $offer->seller_organization_id,
                'origin' => 'manual',
                'state' => States::ORDER_REQUESTED,
                'currency' => $offer->currency,
                'subtotal' => $subtotal,
                'shipping_total' => $shipping,
                'total' => round($subtotal + $shipping, 4),
                'requested_delivery_date' => $data['delivery_date'] ?? null,
                'buyer_note' => $data['note'] ?? null,
                'idempotency_key' => $key,
                'sent_at' => now(),
            ]);

            SupplyOrderLine::create([
                'supply_order_id' => $order->id,
                'offer_id' => $offer->id,
                'title_snapshot' => $offer->title,
                'image_snapshot' => $offer->image_url,
                'unit_snapshot' => $offer->unit,
                'source_type' => $offer->source_type,
                'requested_qty' => $qty,
                'unit_price' => (float) $offer->unit_price,
                'line_total' => $subtotal,
                'sort' => 0,
            ]);

            SupplyEventWriter::record($order, [
                'action' => 'requested',
                'state_to' => States::ORDER_REQUESTED,
                'acting_org' => $buyer->organization_id,
                'offer_id' => $offer->id,
                'after' => ['qty' => $qty, 'total' => $order->total, 'currency' => $offer->currency],
            ]);

            MarketplaceOutbox::enqueue(
                'supply.requested',
                'supply_order',
                $order->public_id,
                MarketplaceOutbox::key('supply.requested', $order->public_id, '1'),
                ['reference' => $order->reference, 'seller_org' => $offer->seller_organization_id],
            );

            return $order;
        });
    }

    /** Seller accepts as-is: terms become immutable and stock is reserved. */
    public function accept(User $seller, SupplyOrder $order): SupplyOrder
    {
        if ((int) $seller->organization_id !== (int) $order->seller_organization_id) {
            abort(404, 'Supply order not found.');
        }

        if (! in_array($order->state, [States::ORDER_REQUESTED, States::ORDER_COUNTERED], true)) {
            abort(422, 'This request can no longer be accepted.');
        }

        return DB::transaction(function () use ($order, $seller) {
            $order->load('lines.offer');

            foreach ($order->lines as $line) {
                $accepted = $line->countered_qty ?? $line->requested_qty;
                $line->forceFill([
                    'accepted_qty' => $accepted,
                    'line_total' => round((float) $accepted * (float) $line->unit_price, 4),
                ])->save();

                $this->inventory->snapshotComponents($line->fresh('offer'), (float) $accepted);
            }

            $subtotal = $order->lines()->sum('line_total');

            $accepted = $this->states->transition($order, States::ORDER_ACCEPTED, [
                'accepted_at' => now(),
                'subtotal' => round((float) $subtotal, 4),
                'total' => round((float) $subtotal + (float) $order->shipping_total, 4),
            ], [
                'action' => 'accepted',
                'acting_org' => $seller->organization_id,
            ]);

            $reserve = $this->inventory->reserve($accepted);

            $reserved = $this->states->transition($accepted, States::ORDER_RESERVED, [
                'reserved_at' => now(),
            ], [
                'action' => 'reserved',
                'acting_org' => $seller->organization_id,
                'after' => ['partial' => $reserve['partial']],
            ]);

            MarketplaceOutbox::enqueue(
                'supply.accepted',
                'supply_order',
                $reserved->public_id,
                MarketplaceOutbox::key('supply.accepted', $reserved->public_id, (string) $reserved->terms_version),
                ['reference' => $reserved->reference, 'partial' => $reserve['partial']],
            );

            return $reserved;
        });
    }

    /** Seller proposes different price/quantity/date. Nothing is reserved. */
    public function counter(User $seller, SupplyOrder $order, array $data): SupplyOrder
    {
        if ((int) $seller->organization_id !== (int) $order->seller_organization_id) {
            abort(404, 'Supply order not found.');
        }

        if ($order->state !== States::ORDER_REQUESTED) {
            abort(422, 'Only a pending request can be countered.');
        }

        return DB::transaction(function () use ($order, $seller, $data) {
            $lines = $order->lines()->get();

            foreach ($lines as $index => $line) {
                $update = [];

                if (isset($data['lines'][$index]['quantity'])) {
                    $update['countered_qty'] = (float) $data['lines'][$index]['quantity'];
                }

                if (isset($data['lines'][$index]['unit_price'])) {
                    $update['unit_price'] = (float) $data['lines'][$index]['unit_price'];
                    $update['line_total'] = round(
                        (float) ($update['countered_qty'] ?? $line->countered_qty ?? $line->requested_qty) * (float) $update['unit_price'],
                        4,
                    );
                }

                if ($update !== []) {
                    $line->forceFill($update)->save();
                }
            }

            $subtotal = $order->lines()->get()->sum(
                fn (SupplyOrderLine $l) => $l->line_total > 0 ? $l->line_total : $l->requested_qty * $l->unit_price,
            );

            return $this->states->transition($order, States::ORDER_COUNTERED, [
                'seller_note' => $data['note'] ?? null,
                'promised_delivery_date' => $data['promised_delivery_date'] ?? $order->promised_delivery_date,
                'subtotal' => round((float) $subtotal, 4),
                'total' => round((float) $subtotal + (float) $order->shipping_total, 4),
                'terms_version' => (int) $order->terms_version + 1,
            ], [
                'action' => 'countered',
                'acting_org' => $seller->organization_id,
                'after' => ['note' => $data['note'] ?? null],
            ]);
        });
    }

    /** Buyer approves a counteroffer — this is the moment stock is reserved. */
    public function acceptCounter(User $buyer, SupplyOrder $order): SupplyOrder
    {
        if ((int) $buyer->organization_id !== (int) $order->buyer_organization_id) {
            abort(404, 'Supply order not found.');
        }

        if ($order->state !== States::ORDER_COUNTERED) {
            abort(422, 'This order has no counteroffer to approve.');
        }

        return DB::transaction(function () use ($order, $buyer) {
            $order->load('lines.offer');

            foreach ($order->lines as $line) {
                $accepted = $line->countered_qty ?? $line->requested_qty;
                $line->forceFill([
                    'accepted_qty' => $accepted,
                    'line_total' => round((float) $accepted * (float) $line->unit_price, 4),
                ])->save();

                $this->inventory->snapshotComponents($line->fresh('offer'), (float) $accepted);
            }

            $subtotal = $order->lines()->sum('line_total');

            $accepted = $this->states->transition($order, States::ORDER_ACCEPTED, [
                'accepted_at' => now(),
                'subtotal' => round((float) $subtotal, 4),
                'total' => round((float) $subtotal + (float) $order->shipping_total, 4),
            ], ['action' => 'counter_accepted', 'acting_org' => $buyer->organization_id]);

            $reserve = $this->inventory->reserve($accepted);

            return $this->states->transition($accepted, States::ORDER_RESERVED, ['reserved_at' => now()], [
                'action' => 'reserved',
                'acting_org' => $buyer->organization_id,
                'after' => ['partial' => $reserve['partial']],
            ]);
        });
    }

    public function decline(User $seller, SupplyOrder $order, ?string $reason): SupplyOrder
    {
        if ((int) $seller->organization_id !== (int) $order->seller_organization_id) {
            abort(404, 'Supply order not found.');
        }

        return $this->states->transition($order, States::ORDER_DECLINED, [
            'decline_reason' => $reason,
        ], ['action' => 'declined', 'acting_org' => $seller->organization_id]);
    }

    /** Cancel before shipment; releases any reservation exactly once. */
    public function cancel(User $actor, SupplyOrder $order, ?string $reason = null): SupplyOrder
    {
        $side = $order->sideFor((int) $actor->organization_id);

        if (! $side) {
            abort(404, 'Supply order not found.');
        }

        if (! in_array($order->state, [States::ORDER_REQUESTED, States::ORDER_COUNTERED, States::ORDER_ACCEPTED, States::ORDER_RESERVED], true)) {
            abort(422, 'This order can no longer be cancelled online. Contact the supplier.');
        }

        return DB::transaction(function () use ($order, $actor, $reason) {
            if (in_array($order->state, [States::ORDER_ACCEPTED, States::ORDER_RESERVED], true)) {
                $this->inventory->release($order);
            }

            return $this->states->transition($order, States::ORDER_CANCELLED, [
                'cancelled_at' => now(),
                'decline_reason' => $reason,
            ], ['action' => 'cancelled', 'acting_org' => $actor->organization_id]);
        });
    }

    /** Seller records a (possibly partial) shipment and deducts that portion. */
    public function ship(User $seller, SupplyOrder $order, array $data): SupplyOrder
    {
        if ((int) $seller->organization_id !== (int) $order->seller_organization_id) {
            abort(404, 'Supply order not found.');
        }

        if (! in_array($order->state, [States::ORDER_RESERVED, States::ORDER_PARTIALLY_SHIPPED], true)) {
            abort(422, 'Only a reserved order can be shipped.');
        }

        return DB::transaction(function () use ($order, $seller, $data) {
            $shipment = \App\Models\Marketplace\Shipment::create([
                'supply_order_id' => $order->id,
                'seller_organization_id' => $seller->organization_id,
                'reference' => $data['reference'] ?? null,
                'carrier' => $data['carrier'] ?? null,
                'tracking_number' => $data['tracking_number'] ?? null,
                'shipped_on' => $data['shipped_on'] ?? now()->toDateString(),
                'promised_on' => $data['promised_on'] ?? $order->promised_delivery_date,
                'created_by' => $seller->id,
            ]);

            $shippedByLine = [];

            foreach ($data['lines'] as $lineId => $qty) {
                $qty = round((float) $qty, 4);

                if ($qty <= 0) {
                    continue;
                }

                \App\Models\Marketplace\ShipmentLine::create([
                    'shipment_id' => $shipment->id,
                    'supply_order_line_id' => (int) $lineId,
                    'quantity' => $qty,
                ]);

                $shippedByLine[(int) $lineId] = $qty;
            }

            if ($shippedByLine === []) {
                abort(422, 'Enter at least one quantity to ship.');
            }

            $this->inventory->confirmShipped($order, $shippedByLine);

            SupplyEventWriter::record($order, [
                'action' => 'shipped',
                'acting_org' => $seller->organization_id,
                'after' => ['shipment' => $shipment->public_id, 'lines' => $shippedByLine],
            ]);

            return $this->states->syncFulfillment($order->fresh());
        });
    }
}
