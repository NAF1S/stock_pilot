<?php

namespace App\Services\Marketplace;

use App\Models\Marketplace\SupplierProfile;
use App\Models\Marketplace\SupplyOffer;

/**
 * Scores eligible offers and explains the score.
 *
 * Deliberately not a black box: every component is a number the buyer can read,
 * and the weights live in config so the trade-off is visible and tunable. No
 * component is inferred from data we do not actually have.
 */
class SupplierRanker
{
    /**
     * @param  list<array<string, mixed>>  $options
     * @return list<array<string, mixed>>  eligible options ranked, best first
     */
    public function rank(array $options): array
    {
        $eligible = array_values(array_filter($options, fn ($o) => $o['eligible']));

        if ($eligible === []) {
            return [];
        }

        $weights = config('marketplace.ranking.weights');
        $minCost = min(array_column($eligible, 'landed_total'));
        $maxCost = max(array_column($eligible, 'landed_total'));
        $minLead = min(array_column($eligible, 'lead_time_days'));
        $maxLead = max(array_column($eligible, 'lead_time_days'));

        $offerIds = array_column($eligible, 'offer_id');
        $profiles = SupplierProfile::whereIn('organization_id', array_column($eligible, 'seller_organization_id'))
            ->get()
            ->keyBy('organization_id');

        foreach ($eligible as &$option) {
            $profile = $profiles->get($option['seller_organization_id']);

            $costScore = $this->invert($option['landed_total'], $minCost, $maxCost);
            $arrivalScore = $this->invert($option['lead_time_days'], $minLead, $maxLead);
            $reliability = $this->reliability($profile);
            $rating = $this->bayesianRating($profile);

            $score = 100 * (
                $weights['landed_cost'] * $costScore
                + $weights['reliability'] * $reliability
                + $weights['arrival_fit'] * $arrivalScore
                + $weights['rating'] * $rating
                // Quantity is already MOQ/multiple/cap-clamped by the matcher, so
                // it satisfies the buyer's requirement by construction.
                + $weights['quantity_fit'] * 1.0
            );

            $option['score'] = round($score, 2);
            $option['score_components'] = [
                'landed_cost' => round($costScore, 4),
                'reliability' => round($reliability, 4),
                'arrival_fit' => round($arrivalScore, 4),
                'rating' => round($rating, 4),
                'quantity_fit' => 1.0,
                'rating_count' => (int) ($profile?->rating_count ?? 0),
                'on_time_rate' => $profile?->on_time_rate,
                'fill_rate' => $profile?->fill_rate,
            ];
        }
        unset($option);

        usort($eligible, fn ($a, $b) => $b['score'] <=> $a['score']);

        foreach ($eligible as $index => &$option) {
            $option['rank'] = $index + 1;
        }

        return $eligible;
    }

    /** Higher is better, normalized across the eligible set. */
    private function invert(float $value, float $min, float $max): float
    {
        if ($max - $min <= 1e-9) {
            return 1.0;
        }

        return max(0.0, min(1.0, ($max - $value) / ($max - $min)));
    }

    /** Operational evidence, missing history gets the neutral prior (0.5). */
    private function reliability(?SupplierProfile $profile): float
    {
        if (! $profile || $profile->completed_order_count === 0) {
            return 0.5;
        }

        $onTime = $profile->on_time_rate !== null ? (float) $profile->on_time_rate : 0.5;
        $fill = $profile->fill_rate !== null ? (float) $profile->fill_rate : 0.5;

        return max(0.0, min(1.0, ($onTime + $fill) / 2));
    }

    /**
     * Bayesian-shrunk review score in 0..1.
     *
     * A single five-star review must not outrank a supplier with fifty 4.5-star
     * orders. `m` is the prior weight; the prior mean is the marketplace average
     * (0.75 => 4/5 stars) until real reviews exist.
     */
    private function bayesianRating(?SupplierProfile $profile): float
    {
        $m = (float) config('marketplace.reviews.prior_weight', 5);
        $prior = 4.0 / 5.0;

        if (! $profile || $profile->rating_count === 0 || $profile->rating_average === null) {
            return $prior;
        }

        $v = (float) $profile->rating_count;
        $avg = (float) $profile->rating_average;

        $shrunk = ($v / ($v + $m)) * $avg + ($m / ($v + $m)) * ($prior * 5);

        return max(0.0, min(1.0, $shrunk / 5));
    }
}
