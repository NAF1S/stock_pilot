<?php

namespace App\Services;

use App\Models\BomLine;
use App\Models\Product;

/**
 * Sellable stock for a combo/kit, derived from the SUB-PRODUCTS it contains.
 *
 * A combo has no stock of its own that matters: it is a promise to hand over
 * the products inside it. So the number of combos that can be sold is governed
 * by whichever sub-product runs out first:
 *
 *     sellable = floor( min over sub-products ( sub_product_stock / qty_per_kit ) )
 *
 * Only recipe lines of type `product` are considered. Raw materials and
 * packaging (`item` lines such as cards, boxes, courier poly) never limit a
 * combo — they are consumed when an order is reserved, but a missing packing
 * item must not make every kit on the shelf look unsellable.
 *
 * A product whose recipe contains no sub-products is not a combo at all and
 * reports null; the caller then uses its own stored available balance.
 *
 * READ-ONLY. This never touches the ledger, reservations or on-hand balances —
 * it only answers "how many could I hand over right now". Everything that moves
 * stock stays in InventoryEngine.
 */
class ComboStock
{
    /** Per-product memo for one request/report pass. */
    private array $memo = [];

    /** Sub-recipes already being resolved on this branch (cycle guard). */
    private array $resolving = [];

    private const MAX_DEPTH = 10;

    /**
     * How many whole combos can be built from current sub-product stock.
     * Returns null when the product is not a combo (no `product` recipe lines).
     */
    public function sellable(?Product $product): ?float
    {
        return $this->resolve($product);
    }

    /**
     * The figure the UI should show as "available": the combo figure for a
     * combo, the stored balance for anything else.
     */
    public function effectiveAvailable(Product $product): float
    {
        $sellable = $this->resolve($product);

        return $sellable ?? $product->available();
    }

    /**
     * Is this product a combo — i.e. does its recipe contain another product?
     * Item-only recipes are ordinary manufactured goods, not combos.
     */
    public function isCombo(Product $product): bool
    {
        return $this->subProductLines($product)->isNotEmpty();
    }

    /** Any recipe at all (items and/or products) — unrelated to combo stock. */
    public function hasRecipe(Product $product): bool
    {
        return $product->relationLoaded('bomLines')
            ? $product->bomLines->isNotEmpty()
            : $product->bomLines()->exists();
    }

    /**
     * The recipe lines that make this a combo: `component_type = product`.
     *
     * @return \Illuminate\Support\Collection<int, BomLine>
     */
    private function subProductLines(Product $product): \Illuminate\Support\Collection
    {
        if ($product->relationLoaded('bomLines')) {
            return $product->bomLines->where('component_type', 'product')->values();
        }

        return $product->bomLines()->where('component_type', 'product')->get();
    }

    private function resolve(?Product $product): ?float
    {
        if (! $product) {
            return null;
        }

        if (array_key_exists($product->id, $this->memo)) {
            return $this->memo[$product->id];
        }

        // A cycle is a data error the recipe editor prevents; report "unknown"
        // rather than inventing a number.
        if (isset($this->resolving[$product->id]) || count($this->resolving) >= self::MAX_DEPTH) {
            return null;
        }

        $lines = $this->subProductLines($product);

        // No sub-products → not a combo.
        if ($lines->isEmpty()) {
            return $this->memo[$product->id] = null;
        }

        $this->resolving[$product->id] = true;

        $limit = INF;

        foreach ($lines as $line) {
            $per = (float) $line->quantity;

            if ($per <= 0) {
                continue; // malformed line: ignore rather than divide by zero
            }

            $sub = $line->componentProduct ?? $line->componentProduct()->first();

            if (! $sub) {
                // A required sub-product is gone: nothing can be assembled.
                unset($this->resolving[$product->id]);

                return $this->memo[$product->id] = 0.0;
            }

            // A sub-product that is itself a combo is limited by its own
            // sub-products; otherwise it is limited by its own stock. A null
            // here means a cyclic sub-recipe — propagate "unknown".
            $subStock = $this->isCombo($sub)
                ? $this->resolveLoaded($sub)
                : $sub->available();

            if ($subStock === null) {
                unset($this->resolving[$product->id]);

                return $this->memo[$product->id] = null;
            }

            $limit = min($limit, $subStock / $per);
        }

        unset($this->resolving[$product->id]);

        $fromSubs = $limit === INF ? 0.0 : floor(max(0.0, $limit) + 1e-9);

        return $this->memo[$product->id] = (float) $fromSubs;
    }

    /**
     * Resolve a sub-product that may not have its recipe eager-loaded. Loads
     * the graph once and memoises, so a deep kit is walked a single time.
     */
    private function resolveLoaded(Product $product): ?float
    {
        if (! $product->relationLoaded('bomLines')) {
            $product->load([
                'bomLines.componentProduct.bomLines.componentProduct',
            ]);
        }

        return $this->resolve($product);
    }
}
