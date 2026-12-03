<?php

namespace App\Services\Inventory;

use App\Models\Item;
use App\Models\ItemMovement;
use App\Models\Product;

/**
 * The only way new non-order code should append to the stock ledger.
 *
 * `sp_item_movements` is append-only: this writer never updates or deletes a row.
 * Callers are responsible for having locked the entity and for having set the new
 * `quantity_on_hand` / `quantity_reserved` *before* calling, so the recorded
 * `on_hand_after` / `reserved_after` match the cache.
 *
 * Marketplace movements use `ref_type='supply_order'` or
 * `ref_type='marketplace_receipt'` — never `'order'`, which is reserved for
 * WooCommerce orders and is what the existing analytics assume.
 */
class InventoryLedgerWriter
{
    /**
     * @param  array{qty_delta?: float, reserved_delta?: float, ref_type: string, ref_id?: int|null, reversal_of?: int|null, reason?: string|null, occurred_at?: mixed, cost_price?: float|null}  $options
     */
    public function write(
        int $organizationId,
        Item|Product $entity,
        string $movementType,
        array $options,
    ): ItemMovement {
        return ItemMovement::create([
            'organization_id' => $organizationId,
            'item_id' => $entity instanceof Item ? $entity->id : null,
            'product_id' => $entity instanceof Product ? $entity->id : null,
            'movement_type' => $movementType,
            'qty_delta' => round((float) ($options['qty_delta'] ?? 0), 4),
            'reserved_delta' => round((float) ($options['reserved_delta'] ?? 0), 4),
            'on_hand_after' => round((float) $entity->quantity_on_hand, 4),
            'reserved_after' => round((float) $entity->quantity_reserved, 4),
            'ref_type' => $options['ref_type'],
            'ref_id' => $options['ref_id'] ?? null,
            'reversal_of' => $options['reversal_of'] ?? null,
            'cost_price_at_movement' => $options['cost_price']
                ?? ($entity instanceof Item ? $entity->cost_price : ($entity->cost ?? 0)),
            'reason' => $options['reason'] ?? null,
            'created_by' => auth()->id(),
            'occurred_at' => $options['occurred_at'] ?? now(),
        ]);
    }

    /** Find the original movement a release/return should point back at. */
    public function originalMovementId(
        int $organizationId,
        Item|Product $entity,
        string $refType,
        int $refId,
        string $movementType,
    ): ?int {
        // Explicit organization predicate + no tenant global scope: the actor may
        // be the counterparty (a buyer releasing the seller's reservation), so
        // letting the scope inject the actor's org would silently find nothing
        // and leave the reversal pointer null.
        $query = ItemMovement::withoutGlobalScope('organization')
            ->where('organization_id', $organizationId)
            ->where('ref_type', $refType)
            ->where('ref_id', $refId)
            ->where('movement_type', $movementType);

        if ($entity instanceof Item) {
            $query->where('item_id', $entity->id);
        } else {
            $query->where('product_id', $entity->id);
        }

        return $query->orderBy('id')->value('id');
    }
}
