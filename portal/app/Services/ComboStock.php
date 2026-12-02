<?php

namespace App\Services;

use App\Models\BomLine;
use App\Models\Product;

/**
 * Sellable ("combo") stock derived from a product's recipe.
 *
 * A kit/combo has no stock of its own that matters: it is a promise to hand
 * over its components. So the number of combos that can be sold is governed by
 * whichever component runs out first:
 *
 *     sellable = floor( min over recipe lines ( component_available / qty_per_kit ) )
 *     ordered  = the product's own finished-goods on-hand, when it has any
 *
 * The own-stock term is what keeps this honest for products that are both
 * assembled (own units count) and sold from a recipe. For a pure combo the
 * own-stock column is normally 0, so the component floor is what you see.
 *
 * READ-ONLY. This never touches the ledger, reservations or on-hand balances —
 * it only answers "how many could I hand over right now". Everything that moves
 * stock stays in InventoryEngine.
 */
class ComboStock
{
    /** Per-product memo for one request/report pass. */
    private array $memo = [];

    /** Sub-recipe products that are already being resolved on this branch. */
    private array $resolving = [];

    private const MAX_DEPTH = 10;

    /**
     * How many whole units of this product can be assembled from available
     * component stock. Returns null when the product has no recipe (it is then
     * an ordinary stocked product and its on-hand figure is authoritative).
     */
    public function sellable(?Product $product): ?float
    {
        return $this->resolve($product);
    }

    /**
     * The figure to show in the UI as "available": component-derived for a
     * recipe product, the stored available for an ordinary one.
     */
    public function effectiveAvailable(Product $product): float
    {
        $sellable = $this->resolve($product);

        return $sellable ?? $product->available();
    }

    public function hasRecipe(Product $product): bool
    {
        return $product->relationLoaded('bomLines')
            ? $product->bomLines->isNotEmpty()
            : $product->bomLines()->exists();
    }

    private function resolve(?Product $product): ?float
    {
        if (! $product) {
            return null;
        }

        if (! $this->hasRecipe($product)) {
            return null;
        }

        if (array_key_exists($product->id, $this->memo)) {
            return $this->memo[$product->id];
        }

        // A cycle is a data error the recipe editor prevents; treat it as "no
        // computable figure" rather than inventing a number.
        if (isset($this->resolving[$product->id]) || count($this->resolving) >= self::MAX_DEPTH) {
            return null;
        }

        $this->resolving[$product->id] = true;

        $lines = $product->relationLoaded('bomLines')
            ? $product->bomLines
            : $product->bomLines()->with(['item', 'componentProduct.bomLines.item', 'componentProduct.bomLines.componentProduct'])->get();

        // A recipe line with no usable component cannot be satisfied at all.
        if ($lines->isEmpty()) {
            unset($this->resolving[$product->id]);

            return $this->memo[$product->id] = null;
        }

        $limit = INF;

        foreach ($lines as $line) {
            $per = (float) $line->quantity;

            if ($per <= 0) {
                continue; // malformed line: ignore rather than divide by zero
            }

            $available = $this->componentAvailable($line);

            if ($available === null) {
                // Component missing/deleted, or a cyclic sub-recipe: we cannot
                // state a number, so report "unknown" rather than "zero".
                unset($this->resolving[$product->id]);

                return $this->memo[$product->id] = null;
            }

            $limit = min($limit, $available / $per);
        }

        unset($this->resolving[$product->id]);

        $fromComponents = $limit === INF ? 0.0 : floor(max(0.0, $limit) + 1e-9);

        return $this->memo[$product->id] = (float) $fromComponents;
    }

    /**
     * Available units of one recipe component, expressed as "kits worth".
     * Returns null when the component cannot be resolved (missing row, or a
     * cyclic sub-recipe we refuse to guess about).
     */
    private function componentAvailable(BomLine $line): ?float
    {
        if ($line->component_type === 'product') {
            $sub = $line->componentProduct ?? $line->componentProduct()->first();

            if (! $sub) {
                return null;
            }

            // A sub-product that is itself assembled is limited by its own
            // recipe. If that cannot be resolved (e.g. a cycle), propagate the
            // null rather than silently falling back to its own stock — that
            // would report a plausible-looking but meaningless number.
            if ($this->hasRecipe($sub)) {
                return $this->resolveLoaded($sub);
            }

            return $sub->available();
        }

        $item = $line->item ?? $line->item()->first();

        if (! $item) {
            return null;
        }

        return round($item->quantity_on_hand - $item->quantity_reserved, 4);
    }

    /**
     * Resolve a sub-product that may not have its recipe eager-loaded. Loads
     * the graph once and memoises, so a deep kit is walked a single time.
     */
    private function resolveLoaded(Product $product): ?float
    {
        if (! $product->relationLoaded('bomLines')) {
            $product->load(['bomLines.item', 'bomLines.componentProduct.bomLines.item', 'bomLines.componentProduct.bomLines.componentProduct']);
        }

        return $this->resolve($product);
    }
}
