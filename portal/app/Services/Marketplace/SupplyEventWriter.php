<?php

namespace App\Services\Marketplace;

use App\Models\Marketplace\SupplyEvent;
use App\Models\Marketplace\SupplyOrder;

/**
 * Append-only audit trail for supply-network actions.
 *
 * Every commercial transition records who acted, on which side, and what changed.
 * Rows are never updated or deleted.
 */
class SupplyEventWriter
{
    /**
     * @param  array{action: string, state_from?: string|null, state_to?: string|null, actor_kind?: string, before?: array|null, after?: array|null, idempotency_key?: string|null, counterparty?: int|null, offer_id?: int|null, acting_org?: int|null}  $data
     */
    public static function record(?SupplyOrder $order, array $data): SupplyEvent
    {
        $actor = auth()->user();

        $actingOrg = $data['acting_org']
            ?? ($actor?->organization_id)
            ?? ($order?->seller_organization_id);

        $counterparty = $data['counterparty'] ?? null;

        if ($counterparty === null && $order && $actingOrg !== null) {
            $counterparty = $actingOrg === $order->buyer_organization_id
                ? $order->seller_organization_id
                : $order->buyer_organization_id;
        }

        return SupplyEvent::create([
            'supply_order_id' => $order?->id,
            'offer_id' => $data['offer_id'] ?? null,
            'acting_organization_id' => $actingOrg,
            'counterparty_organization_id' => $counterparty,
            'actor_user_id' => $actor?->id,
            'actor_kind' => $data['actor_kind'] ?? ($actor ? 'user' : 'system'),
            'action' => $data['action'],
            'state_from' => $data['state_from'] ?? null,
            'state_to' => $data['state_to'] ?? null,
            'idempotency_key' => $data['idempotency_key'] ?? null,
            'before' => $data['before'] ?? null,
            'after' => $data['after'] ?? null,
            'occurred_at' => now(),
        ]);
    }
}
