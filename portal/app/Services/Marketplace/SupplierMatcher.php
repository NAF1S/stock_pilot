<?php

namespace App\Services\Marketplace;

use App\Marketplace\States;
use App\Models\Marketplace\SupplyOffer;
use App\Models\Marketplace\SupplyOrderLine;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Item;
use App\Services\ComboStock;

/**
 * Turns the numeric need into concrete, constraint-checked offers.
 *
 * Every rejection is recorded with a machine-readable reason, so a buyer asking
 * "why isn't this supplier listed?" gets an answer instead of silence. Nothing
 * here scores or ranks — that is SupplierRanker's job.
 */
class SupplierMatcher
{
    public function __construct(
        private MarketplacePartyContext $parties,
        private OfferAvailability $availability,
        private ComboStock $comboStock,
    ) {}

    /**
     * @param  array<string, mixed>  $plan
     * @param  list<int>  $supplierPriority  ordered seller org ids (favorites first)
     * @return list<array<string, mixed>>
     */
    public function options(array $plan, int $buyerOrgId, array $supplierPriority = [], bool $allowFallback = true): array
    {
        $need = (float) $plan['required_qty'];

        if ($need <= 0) {
            return [];
        }

        $query = $this->parties->discoverableOfferQuery($buyerOrgId);

        // Restrict to the buyer's chosen sellers unless fallback is allowed.
        if ($supplierPriority !== [] && ! $allowFallback) {
            $query->whereIn('seller_organization_id', $supplierPriority);
        }

        $offers = $query->with([])->limit(200)->get();

        $results = [];

        foreach ($offers as $offer) {
            $results[] = $this->evaluate($offer, $plan, $buyerOrgId, $supplierPriority);
        }

        // Cheapest landed cost first; ranking happens later on eligible rows.
        usort($results, fn ($a, $b) => ($a['landed_total'] ?? PHP_FLOAT_MAX) <=> ($b['landed_total'] ?? PHP_FLOAT_MAX));

        return array_slice($results, 0, (int) config('marketplace.planning.max_options', 25));
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    public function evaluate(SupplyOffer $offer, array $plan, int $buyerOrgId, array $supplierPriority = []): array
    {
        $reasons = [];

        if ($offer->currency !== $plan['currency']) {
            $reasons[] = 'currency_mismatch';
        }

        if (! $this->sourceIsEligible($offer)) {
            $reasons[] = 'source_unavailable';
        }

        $available = $this->sourceAvailable($offer);
        $needed = (float) $plan['required_qty'];

        $quantity = $offer->roundToMultiple($needed);
        $quantity = $offer->clampToLimits($quantity);

        if ($available > 0 && $quantity > $available + 1e-6) {
            // Ordering more than the seller currently holds is a legitimate
            // rejection for automatic purchasing, but a buyer may still ask.
            $reasons[] = 'insufficient_supply';
        }

        if ($available <= 0) {
            $reasons[] = 'no_stock';
        }

        $lead = (int) $offer->lead_time_days;
        $expectedArrival = now()->addDays($lead)->startOfDay();
        $inTime = $plan['projected_stockout_on'] === null
            || $expectedArrival->lessThanOrEqualTo($plan['projected_stockout_on']);

        // A late arrival is a WARNING, not a rejection. If an item is already at
        // zero, every possible arrival is "late" — excluding them all would leave
        // the buyer with an empty comparison exactly when they most need to buy.
        // The flag is surfaced and the ranker penalises it.

        $shipping = (float) $offer->shipping_charge;
        $landed = round($quantity * (float) $offer->unit_price + $shipping, 4);

        if ($plan['budget_cap'] !== null && $landed > (float) $plan['budget_cap'] + 1e-6) {
            $reasons[] = 'over_budget';
        }

        if (in_array($offer->seller_organization_id, $supplierPriority, true)) {
            // Favorites are a preference, never a silent score boost.
            $reasons = array_values(array_diff($reasons, []));
        }

        $seller = Organization::find($offer->seller_organization_id);

        return [
            'offer_id' => $offer->id,
            'offer_public_id' => $offer->public_id,
            'seller_organization_id' => $offer->seller_organization_id,
            'seller_name' => $seller?->name,
            'is_favorite' => in_array($offer->seller_organization_id, $supplierPriority, true),
            'title' => $offer->title,
            'image_url' => $offer->image_state === States::IMAGE_READY
                ? url('/api/marketplace/offer-images/'.$offer->public_id)
                : $offer->image_url,
            'unit' => $offer->unit,
            'currency' => $offer->currency,
            'unit_price' => (float) $offer->unit_price,
            'quantity' => $quantity,
            'shipping' => $shipping,
            'landed_total' => $landed,
            'lead_time_days' => $lead,
            'expected_arrival_on' => $expectedArrival->toDateString(),
            'arrives_in_time' => $inTime,
            'available_to_sell' => round($available, 4),
            'eligible' => $reasons === [],
            'rejection_reasons' => $reasons,
        ];
    }

    private function sourceIsEligible(SupplyOffer $offer): bool
    {
        if ($offer->source_type === 'product') {
            $product = Product::withoutGlobalScope('organization')
                ->where('organization_id', $offer->seller_organization_id)
                ->find($offer->source_id);

            return $product !== null && $product->is_active && ! $product->is_discontinued;
        }

        $item = Item::withoutGlobalScope('organization')
            ->where('organization_id', $offer->seller_organization_id)
            ->find($offer->source_id);

        return $item !== null && $item->is_active && ! $item->is_discontinued;
    }

    private function sourceAvailable(SupplyOffer $offer): float
    {
        if ($offer->source_type === 'product') {
            $product = Product::withoutGlobalScope('organization')
                ->where('organization_id', $offer->seller_organization_id)
                ->find($offer->source_id);

            if (! $product) {
                return 0.0;
            }

            $available = (float) $this->comboStock->effectiveAvailable($product);
        } else {
            $item = Item::withoutGlobalScope('organization')
                ->where('organization_id', $offer->seller_organization_id)
                ->find($offer->source_id);

            $available = $item ? (float) $item->available : 0.0;
        }

        return max(0.0, $available);
    }
}
