<?php

namespace App\Services\Marketplace;

use App\Marketplace\States;
use App\Models\Item;
use App\Models\Product;
use App\Services\ComboStock;

/**
 * Resolves how much of a seller-owned inventory record can be sold.
 *
 * This is the one place the marketplace asks "how many could I hand over?" and
 * it deliberately delegates to the existing rules instead of re-deriving them:
 *
 * - a combo is limited by its sub-products (ComboStock), never by packaging;
 * - an ordinary product is limited by its own unreserved balance;
 * - a raw item is limited by its own unreserved balance.
 *
 * Read-only. No ledger writes, no balance changes.
 */
class OfferAvailability
{
    public function __construct(private ComboStock $comboStock) {}

    public function forSource(string $sourceType, Item|Product $source): float
    {
        if ($sourceType === 'product' && $source instanceof Product) {
            return max(0.0, (float) $this->comboStock->effectiveAvailable($source));
        }

        $available = $source instanceof Product ? $source->available() : $source->available;

        return max(0.0, (float) $available);
    }

    /**
     * What a buyer is allowed to see, per the seller's chosen visibility.
     *
     * "hidden" tells the buyer nothing; "in_stock" only says whether anything
     * exists; "range" gives a coarse band; "exact" gives the real number. Never
     * leak raw on-hand or reserved quantities through any of them.
     *
     * @return array{visibility: string, label: string, in_stock: bool, exact: float|null}
     */
    public function describe(float $available, string $visibility, ?float $cap = null): array
    {
        $capped = $cap !== null ? min($available, max(0.0, $cap)) : $available;
        $inStock = $capped > 0;

        return match ($visibility) {
            States::AVAILABILITY_EXACT => [
                'visibility' => States::AVAILABILITY_EXACT,
                'label' => $inStock ? number_format($capped, 0).' available' : 'Out of stock',
                'in_stock' => $inStock,
                'exact' => $capped,
            ],
            States::AVAILABILITY_RANGE => [
                'visibility' => States::AVAILABILITY_RANGE,
                'label' => $this->rangeLabel($capped),
                'in_stock' => $inStock,
                'exact' => null,
            ],
            States::AVAILABILITY_IN_STOCK => [
                'visibility' => States::AVAILABILITY_IN_STOCK,
                'label' => $inStock ? 'In stock' : 'Out of stock',
                'in_stock' => $inStock,
                'exact' => null,
            ],
            default => [
                'visibility' => States::AVAILABILITY_HIDDEN,
                'label' => 'Availability on request',
                'in_stock' => $inStock,
                'exact' => null,
            ],
        };
    }

    /** Coarse bucket so the exact stock level stays private. */
    private function rangeLabel(float $available): string
    {
        if ($available <= 0) {
            return 'Out of stock';
        }

        return match (true) {
            $available < 10 => 'Under 10 available',
            $available < 50 => '10–49 available',
            $available < 100 => '50–99 available',
            $available < 500 => '100–499 available',
            default => '500+ available',
        };
    }
}
