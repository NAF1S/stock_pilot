<?php

namespace App\Services\Marketplace;

use App\Marketplace\States;
use App\Models\Item;
use App\Models\Marketplace\GoodsReceipt;
use App\Models\Marketplace\GoodsReceiptLine;
use App\Models\Marketplace\SupplyOrder;
use App\Models\Marketplace\SupplyOrderLine;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Buyer-side goods receipt: the only place purchased units enter the buyer's stock.
 *
 * Deliberately separate from shipment. A seller shipping is not stock arriving;
 * only a receipt adds `purchase_in`, and only the buyer can create one.
 */
class GoodsReceiptService
{
    public function __construct(
        private MarketplaceInventoryService $inventory,
        private SupplyOrderStateMachine $states,
        private MarketplacePartyContext $parties,
    ) {}

    /**
     * @param  array{reference?: string|null, note?: string|null, shipment_id?: int|null, received_at?: string|null, lines: list<array{line_id: int, target_type: string, target_id: int, quantity: float, rejected_quantity?: float, unit_cost?: float|null, discrepancy_reason?: string|null}>}  $data
     */
    public function receive(User $buyer, SupplyOrder $order, array $data): GoodsReceipt
    {
        $this->parties->requireSide($order, (int) $buyer->organization_id, 'buyer');

        if (! in_array($order->state, [States::ORDER_PARTIALLY_SHIPPED, States::ORDER_SHIPPED, States::ORDER_RESERVED], true)) {
            abort(422, 'There is nothing to receive on this order.');
        }

        return DB::transaction(function () use ($order, $buyer, $data) {
            $receipt = GoodsReceipt::create([
                'supply_order_id' => $order->id,
                'shipment_id' => $data['shipment_id'] ?? null,
                'buyer_organization_id' => $buyer->organization_id,
                'reference' => $data['reference'] ?? null,
                'note' => $data['note'] ?? null,
                'received_by' => $buyer->id,
                'received_at' => $data['received_at'] ?? now(),
            ]);

            foreach ($data['lines'] as $row) {
                $this->receiveLine($receipt, $order, $row);
            }

            $this->refreshReceiptState($order);

            $updated = $this->states->syncFulfillment($order->fresh());

            // Everything shipped and received means the order is done.
            if ($updated->receipt_state === States::RECEIPT_COMPLETE && $updated->state === States::ORDER_RECEIVED) {
                $this->states->transition($updated, States::ORDER_COMPLETED, ['completed_at' => now()], [
                    'action' => 'completed',
                    'acting_org' => $buyer->organization_id,
                ]);
            }

            return $receipt->fresh('lines');
        });
    }

    private function receiveLine(GoodsReceipt $receipt, SupplyOrder $order, array $row): void
    {
        $line = SupplyOrderLine::where('supply_order_id', $order->id)->find($row['line_id']);

        if (! $line) {
            abort(422, 'A receipt line does not belong to this order.');
        }

        $quantity = round((float) $row['quantity'], 4);
        $rejected = round((float) ($row['rejected_quantity'] ?? 0), 4);

        if ($quantity < 0 || $rejected < 0) {
            abort(422, 'Received quantities cannot be negative.');
        }

        if ($quantity + $rejected <= 0) {
            abort(422, 'Enter a received or rejected quantity.');
        }

        if ($quantity + $rejected > $line->remainingToReceive() + 1e-6) {
            abort(422, sprintf('Cannot receive %s of %s — only %s remains outstanding.', $quantity, $line->title_snapshot, $line->remainingToReceive()));
        }

        // The buyer must own the target, whatever they picked.
        $targetType = $row['target_type'];
        $target = $targetType === 'item'
            ? Item::where('organization_id', $order->buyer_organization_id)->find($row['target_id'])
            : Product::where('organization_id', $order->buyer_organization_id)->find($row['target_id']);

        if (! $target) {
            abort(422, 'The selected receiving target does not belong to your organization.');
        }

        $unitCost = isset($row['unit_cost']) && $row['unit_cost'] !== null
            ? round((float) $row['unit_cost'], 4)
            : (float) $line->unit_price;

        $movementId = null;

        if ($quantity > 0) {
            $movementId = $this->inventory->receive(
                $order,
                $line,
                $targetType,
                (int) $target->id,
                $quantity,
                $unitCost,
            );
        }

        GoodsReceiptLine::create([
            'goods_receipt_id' => $receipt->id,
            'supply_order_line_id' => $line->id,
            'target_type' => $targetType,
            'target_id' => $target->id,
            'quantity' => $quantity,
            'rejected_quantity' => $rejected,
            'unit_cost' => $unitCost,
            'discrepancy_reason' => $row['discrepancy_reason'] ?? null,
            'movement_id' => $movementId,
        ]);

        $line->forceFill([
            'received_qty' => round((float) $line->received_qty + $quantity, 4),
            'rejected_qty' => round((float) $line->rejected_qty + $rejected, 4),
        ])->save();

        SupplyEventWriter::record($order, [
            'action' => 'received',
            'acting_org' => $order->buyer_organization_id,
            'after' => [
                'line_id' => $line->id,
                'quantity' => $quantity,
                'rejected' => $rejected,
                'target' => $targetType.':'.$target->id,
                'movement_id' => $movementId,
            ],
        ]);
    }

    private function refreshReceiptState(SupplyOrder $order): void
    {
        $lines = $order->lines()->get();

        $anyReceived = $lines->some(fn ($l) => $l->received_qty + $l->rejected_qty > 0);
        $allReceived = $lines->every(fn ($l) => $l->received_qty + $l->rejected_qty + 1e-6 >= $l->shipped_qty && $l->shipped_qty > 0);

        $state = match (true) {
            $allReceived => States::RECEIPT_COMPLETE,
            $anyReceived => States::RECEIPT_PARTIAL,
            default => States::RECEIPT_NONE,
        };

        $order->forceFill(['receipt_state' => $state])->save();
    }
}
