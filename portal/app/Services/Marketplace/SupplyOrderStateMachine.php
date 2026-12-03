<?php

namespace App\Services\Marketplace;

use App\Marketplace\States;
use App\Models\Marketplace\SupplyOrder;
use Illuminate\Support\Facades\DB;

/**
 * Enforces the legal transition table and records every state change.
 *
 * Callers perform the stock work inside their own transaction; this class only
 * guards the document's lifecycle so an illegal move is a 422 rather than a
 * silent overwrite. `lockForUpdate()` + `lock_version` makes concurrent actions
 * on one order serialize instead of interleaving.
 */
class SupplyOrderStateMachine
{
    public function transition(
        SupplyOrder $order,
        string $to,
        array $attributes = [],
        array $event = [],
    ): SupplyOrder {
        return DB::transaction(function () use ($order, $to, $attributes, $event) {
            /** @var SupplyOrder $locked */
            $locked = SupplyOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $from = $locked->state;

            if ($from !== $to && ! States::canTransition($from, $to)) {
                abort(422, sprintf('Cannot move this order from %s to %s.', $from, $to));
            }

            if ($from === $to) {
                // Idempotent repeat: no second state change, no second event.
                return $locked;
            }

            $locked->fill($attributes + ['state' => $to]);
            $locked->lock_version = (int) $locked->lock_version + 1;
            $locked->save();

            SupplyEventWriter::record($locked, $event + [
                'action' => $event['action'] ?? ('state:'.$to),
                'state_from' => $from,
                'state_to' => $to,
            ]);

            return $locked;
        });
    }

    /** Recompute the fulfillment state after shipments/receipts. */
    public function syncFulfillment(SupplyOrder $order): SupplyOrder
    {
        $lines = $order->lines()->get();

        $allShipped = $lines->every(fn ($l) => $l->shipped_qty + 1e-6 >= ($l->accepted_qty ?? 0));
        $anyShipped = $lines->some(fn ($l) => $l->shipped_qty > 0);
        $allReceived = $lines->every(fn ($l) => $l->received_qty + $l->rejected_qty + 1e-6 >= $l->shipped_qty);

        $next = match (true) {
            $allReceived && $anyShipped => States::ORDER_RECEIVED,
            $allShipped => States::ORDER_SHIPPED,
            $anyShipped => States::ORDER_PARTIALLY_SHIPPED,
            default => $order->state,
        };

        if ($next !== $order->state && States::canTransition($order->state, $next)) {
            return $this->transition($order, $next, [], ['action' => 'fulfillment:'.$next]);
        }

        return $order;
    }
}
