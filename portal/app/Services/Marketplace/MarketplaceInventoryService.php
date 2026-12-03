<?php

namespace App\Services\Marketplace;

use App\Models\BomLine;
use App\Models\Item;
use App\Models\Marketplace\SupplyInventoryOperation;
use App\Models\Marketplace\SupplyOrder;
use App\Models\Marketplace\SupplyOrderComponent;
use App\Models\Marketplace\SupplyOrderLine;
use App\Models\Product;
use App\Services\BomExpander;
use App\Services\Inventory\InventoryEntityLocker;
use App\Services\Inventory\InventoryLedgerWriter;
use App\Services\LowStockNotifier;
use Illuminate\Support\Facades\DB;

/**
 * The single authority for marketplace-driven stock movement.
 *
 * It deliberately does NOT reuse InventoryEngine: that engine is bound to a
 * WooCommerce Order (required `woocommerce_id`, store-scoped uniqueness, status
 * mapping). Fabricating a Woo order to move supply stock would corrupt the order
 * list and the Woo lifecycle. Instead this service reuses the *primitives* the
 * engine relies on — deterministic locking, append-only ledger writes, and the
 * same BOM expansion — and records marketplace movements under distinct ref
 * types so existing analytics never mistake them for customer demand.
 *
 * Safety rules enforced here:
 *  - one business operation per key (DB-unique), so replays cannot double-count;
 *  - entities locked in ascending id order;
 *  - ledger rows are only ever appended;
 *  - seller and buyer operations are separate; nothing is a silent transfer.
 */
class MarketplaceInventoryService
{
    public const REF_ORDER = 'supply_order';

    public const REF_RECEIPT = 'marketplace_receipt';

    public function __construct(
        private BomExpander $expander,
        private InventoryEntityLocker $locker,
        private InventoryLedgerWriter $ledger,
        private LowStockNotifier $notifier,
    ) {}

    /**
     * Snapshot every component a line will consume at acceptance time.
     *
     * @return list<SupplyOrderComponent>
     */
    public function snapshotComponents(SupplyOrderLine $line, float $acceptedQty): array
    {
        $offer = $line->offer;

        if (! $offer) {
            abort(422, 'This order line is no longer linked to a supply offer.');
        }

        $created = [];

        if ($line->source_type === 'product') {
            $product = Product::withoutGlobalScope('organization')
                ->where('organization_id', $offer->seller_organization_id)
                ->find($offer->source_id);

            if (! $product) {
                abort(422, 'The listed product no longer exists.');
            }

            $expansion = $this->expander->expandForQuantity($product, $acceptedQty);

            if ($expansion['cycle_error']) {
                abort(422, 'The listed product has a cyclic recipe and cannot be supplied.');
            }

            foreach ($expansion['rows'] as $row) {
                $created[] = SupplyOrderComponent::updateOrCreate(
                    [
                        'supply_order_line_id' => $line->id,
                        'entity_type' => $row['item_id'] !== null ? 'item' : 'product',
                        'entity_id' => $row['item_id'] ?? $row['component_product_id'],
                    ],
                    [
                        'supply_order_id' => $line->supply_order_id,
                        'quantity_per_seller_unit' => round($row['quantity_per_unit'], 4),
                        'accepted_qty' => round($row['total_quantity'], 4),
                        'state' => 'pending',
                    ],
                );
            }

            // Same blocker the recipe editor reports: a missing recipe line means
            // the product cannot actually be handed over.
            if ($created === []) {
                abort(422, 'The listed product has no stockable components.');
            }

            return $created;
        }

        // Raw item offer: the item itself is the only component.
        $created[] = SupplyOrderComponent::updateOrCreate(
            [
                'supply_order_line_id' => $line->id,
                'entity_type' => 'item',
                'entity_id' => $offer->source_id,
            ],
            [
                'supply_order_id' => $line->supply_order_id,
                'quantity_per_seller_unit' => 1,
                'accepted_qty' => round($acceptedQty, 4),
                'state' => 'pending',
            ],
        );

        return $created;
    }

    /**
     * Reserve every not-yet-reserved component of an accepted order.
     *
     * Partial stock is allowed and reported: `partial: true` means the seller
     * cannot fully honour the order and must adjust it. Reserving more than is
     * available is exactly what the existing engine does too (negative available
     * is the visible shortfall), so behaviour stays consistent.
     *
     * @return array{reserved: int, partial: bool, item_ids: list<int>, product_ids: list<int>}
     */
    public function reserve(SupplyOrder $order): array
    {
        $orgId = $order->seller_organization_id;
        $components = SupplyOrderComponent::where('supply_order_id', $order->id)
            ->where('state', 'pending')
            ->orderBy('id')
            ->get();

        if ($components->isEmpty()) {
            return ['reserved' => 0, 'partial' => false, 'item_ids' => [], 'product_ids' => []];
        }

        $locked = $this->locker->lockMany(
            $components->map(fn (SupplyOrderComponent $c) => ['type' => $c->entity_type, 'id' => (int) $c->entity_id])->all()
        );

        $itemIds = [];
        $productIds = [];
        $partial = false;

        foreach ($components as $component) {
            $entity = $this->locker->resolve($locked, $component->entity_type, (int) $component->entity_id);

            if (! $entity) {
                abort(422, 'A component on this order no longer exists.');
            }

            $key = SupplyInventoryOperation::key('reserve', (string) $order->id, (string) $component->id);

            if (! $this->claim($key, $order, $component, $component->entity_type, (int) $component->entity_id, 'reserve', (float) $component->accepted_qty)) {
                continue; // already reserved by an earlier attempt
            }

            $needed = round((float) $component->accepted_qty, 4);
            $available = round((float) $entity->quantity_on_hand - (float) $entity->quantity_reserved, 4);

            if ($available < $needed) {
                $partial = true;
            }

            // Reserve the full accepted quantity, exactly like InventoryEngine:
            // the shortfall stays visible as negative available.
            $entity->quantity_reserved = round((float) $entity->quantity_reserved + $needed, 4);
            $entity->save();

            $component->forceFill([
                'reserved_qty' => $needed,
                'state' => $available < $needed ? 'partial' : 'reserved',
            ])->save();

            $movement = $this->ledger->write($orgId, $entity, 'reserve', [
                'reserved_delta' => $needed,
                'ref_type' => self::REF_ORDER,
                'ref_id' => $order->id,
                'reason' => sprintf('supply order %s reserve — %s', $order->reference, $entity->name),
            ]);

            SupplyInventoryOperation::where('operation_key', $key)->update(['movement_id' => $movement->id]);

            if ($entity instanceof Item) {
                $itemIds[] = $entity->id;
            } else {
                $productIds[] = $entity->id;
            }
        }

        $this->notifier->evaluateForItems(array_values(array_unique($itemIds)), $orgId);
        $this->notifier->evaluateForProducts(array_values(array_unique($productIds)), $orgId);

        return [
            'reserved' => count($itemIds) + count($productIds),
            'partial' => $partial,
            'item_ids' => array_values(array_unique($itemIds)),
            'product_ids' => array_values(array_unique($productIds)),
        ];
    }

    /**
     * Release everything still held for an order (cancellation before shipment).
     *
     * @return array{released: int}
     */
    public function release(SupplyOrder $order): array
    {
        $orgId = $order->seller_organization_id;

        $components = SupplyOrderComponent::where('supply_order_id', $order->id)
            ->whereIn('state', ['reserved', 'partial', 'confirmed'])
            ->orderBy('id')
            ->get();

        $released = 0;

        foreach ($components as $component) {
            $outstanding = $component->outstandingReserved();

            if ($outstanding <= 0) {
                continue;
            }

            $locked = $this->locker->lockMany([['type' => $component->entity_type, 'id' => (int) $component->entity_id]]);
            $entity = $this->locker->resolve($locked, $component->entity_type, (int) $component->entity_id);

            if (! $entity) {
                continue;
            }

            $key = SupplyInventoryOperation::key('release', (string) $order->id, (string) $component->id);

            if (! $this->claim($key, $order, $component, $component->entity_type, (int) $component->entity_id, 'release', $outstanding)) {
                continue;
            }

            $entity->quantity_reserved = round(max(0.0, (float) $entity->quantity_reserved - $outstanding), 4);
            $entity->save();

            $component->forceFill([
                'released_qty' => round((float) $component->released_qty + $outstanding, 4),
                'state' => 'released',
            ])->save();

            $movement = $this->ledger->write($orgId, $entity, 'release', [
                'reserved_delta' => -$outstanding,
                'ref_type' => self::REF_ORDER,
                'ref_id' => $order->id,
                'reversal_of' => $this->ledger->originalMovementId($orgId, $entity, self::REF_ORDER, $order->id, 'reserve'),
                'reason' => sprintf('supply order %s release — %s', $order->reference, $entity->name),
            ]);

            SupplyInventoryOperation::where('operation_key', $key)->update(['movement_id' => $movement->id]);

            $released++;
        }

        return ['released' => $released];
    }

    /**
     * Deduct the shipped quantity: on-hand down and the matching reservation
     * down, in one append-only `confirm` row per component.
     *
     * Only the *newly shipped* portion is confirmed, so partial shipments are
     * incremental and cannot double-deduct.
     *
     * @param  array<int, float>  $shippedByLine  supply_order_line_id => quantity shipped now
     * @return array{confirmed: int}
     */
    public function confirmShipped(SupplyOrder $order, array $shippedByLine): array
    {
        $orgId = $order->seller_organization_id;
        $confirmed = 0;

        foreach ($shippedByLine as $lineId => $quantity) {
            $quantity = round((float) $quantity, 4);

            if ($quantity <= 0) {
                continue;
            }

            $line = SupplyOrderLine::where('supply_order_id', $order->id)->find($lineId);

            if (! $line) {
                abort(422, 'A shipped line does not belong to this order.');
            }

            if ($quantity > $line->remainingToShip() + 1e-6) {
                abort(422, sprintf('Cannot ship %s of %s — only %s remains.', $quantity, $line->title_snapshot, $line->remainingToShip()));
            }

            $components = SupplyOrderComponent::where('supply_order_line_id', $line->id)->orderBy('id')->get();

            foreach ($components as $component) {
                $perUnit = (float) $component->quantity_per_seller_unit;
                $toConfirm = round($quantity * $perUnit, 4);

                if ($toConfirm <= 0) {
                    continue;
                }

                $key = SupplyInventoryOperation::key('confirm', (string) $order->id, (string) $line->id, (string) $component->id, (string) $quantity);

                if (! $this->claim($key, $order, $component, $component->entity_type, (int) $component->entity_id, 'confirm', $toConfirm)) {
                    continue;
                }

                $locked = $this->locker->lockMany([['type' => $component->entity_type, 'id' => (int) $component->entity_id]]);
                $entity = $this->locker->resolve($locked, $component->entity_type, (int) $component->entity_id);

                if (! $entity) {
                    continue;
                }

                // Never confirm more than still sits in this component's reservation.
                $reservedAvailable = max(0.0, round((float) $entity->quantity_reserved, 4));
                $deductReserved = min($toConfirm, $reservedAvailable);

                $entity->quantity_on_hand = round((float) $entity->quantity_on_hand - $toConfirm, 4);
                $entity->quantity_reserved = round(max(0.0, (float) $entity->quantity_reserved - $deductReserved), 4);
                $entity->save();

                $component->forceFill([
                    'confirmed_qty' => round((float) $component->confirmed_qty + $toConfirm, 4),
                    'state' => 'confirmed',
                ])->save();

                $movement = $this->ledger->write($orgId, $entity, 'confirm', [
                    'qty_delta' => -$toConfirm,
                    'reserved_delta' => -$deductReserved,
                    'ref_type' => self::REF_ORDER,
                    'ref_id' => $order->id,
                    'reason' => sprintf('supply order %s shipped — %s', $order->reference, $entity->name),
                ]);

                SupplyInventoryOperation::where('operation_key', $key)->update(['movement_id' => $movement->id]);

                $confirmed++;
            }

            $line->shipped_qty = round((float) $line->shipped_qty + $quantity, 4);
            $line->save();
        }

        return ['confirmed' => $confirmed];
    }

    /**
     * Add received units to the BUYER's stock. Never touches the seller.
     *
     * @return array{movements: list<int>}
     */
    public function receive(
        SupplyOrder $order,
        SupplyOrderLine $line,
        string $targetType,
        int $targetId,
        float $quantity,
        float $unitCost,
        ?int $receiptLineId = null,
    ): ?int {
        $quantity = round($quantity, 4);

        if ($quantity <= 0) {
            return null;
        }

        $key = SupplyInventoryOperation::key('receive', (string) $order->id, (string) $line->id, $targetType, (string) $targetId, (string) $quantity, (string) ($receiptLineId ?? 0));

        if (! $this->claim($key, $order, null, $targetType, $targetId, 'receive', $quantity)) {
            return null;
        }

        $locked = $this->locker->lockMany([['type' => $targetType, 'id' => $targetId]]);
        $entity = $this->locker->resolve($locked, $targetType, $targetId);

        if (! $entity) {
            abort(422, 'The selected receiving target no longer exists.');
        }

        $entity->quantity_on_hand = round((float) $entity->quantity_on_hand + $quantity, 4);
        $entity->save();

        $movement = $this->ledger->write($order->buyer_organization_id, $entity, 'purchase_in', [
            'qty_delta' => $quantity,
            'ref_type' => self::REF_RECEIPT,
            'ref_id' => $order->id,
            'cost_price' => $unitCost,
            'reason' => sprintf('supply order %s received — %s', $order->reference, $entity->name),
        ]);

        SupplyInventoryOperation::where('operation_key', $key)->update(['movement_id' => $movement->id]);

        return $movement->id;
    }

    /**
     * Claim a business operation exactly once.
     *
     * The unique index on `operation_key` is the real guard: two concurrent
     * workers racing on the same key means the second insert throws, and this
     * returns false instead of moving stock twice.
     */
    private function claim(
        string $key,
        SupplyOrder $order,
        ?SupplyOrderComponent $component,
        ?string $entityType,
        ?int $entityId,
        string $action,
        float $quantity,
    ): bool {
        if (SupplyInventoryOperation::where('operation_key', $key)->exists()) {
            return false;
        }

        try {
            DB::transaction(function () use ($key, $order, $component, $entityType, $entityId, $action, $quantity) {
                SupplyInventoryOperation::create([
                    'operation_key' => $key,
                    'supply_order_id' => $order->id,
                    'supply_order_line_id' => $component?->supply_order_line_id,
                    'entity_type' => $entityType,
                    'entity_id' => $entityId,
                    'action' => $action,
                    'quantity' => $quantity,
                ]);
            });
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            return false; // another worker won the race
        }

        return true;
    }
}
