<?php

namespace App\Services\Inventory;

use App\Models\Item;
use App\Models\Product;
use Illuminate\Support\Collection;

/**
 * Deterministic entity locking for any code path that moves stock.
 *
 * Items and products are always locked in ascending id order within their own
 * table. Two concurrent operations that touch the same set therefore acquire the
 * same locks in the same sequence and cannot deadlock each other.
 *
 * IMPORTANT: these queries deliberately bypass the `organization` global scope.
 * They receive explicit entity ids that the caller has ALREADY authorized, and
 * the actor is not always the owner: a buyer cancelling a supply order must be
 * able to release the seller's reservation. Leaving the tenant scope on would
 * silently return no row and skip the stock work — a fail-open that looks like
 * success.
 */
class InventoryEntityLocker
{
    /**
     * @param  list<array{type: string, id: int}>  $entities
     * @return array{item: Collection<int, Item>, product: Collection<int, Product>}
     */
    public function lockMany(array $entities): array
    {
        $itemIds = $this->idsFor($entities, 'item');
        $productIds = $this->idsFor($entities, 'product');

        $items = Item::withoutGlobalScope('organization')
            ->whereIn('id', $itemIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        $products = Product::withoutGlobalScope('organization')
            ->whereIn('id', $productIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        return ['item' => $items, 'product' => $products];
    }

    /**
     * @param  array{item: Collection<int, Item>, product: Collection<int, Product>}  $locked
     */
    public function resolve(array $locked, string $type, int $id): Item|Product|null
    {
        return $type === 'item' ? $locked['item']->get($id) : $locked['product']->get($id);
    }

    /**
     * @param  list<array{type: string, id: int}>  $entities
     * @return list<int>
     */
    private function idsFor(array $entities, string $type): array
    {
        return collect($entities)
            ->where('type', $type)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }
}
