<?php

namespace App\Services\Marketplace;

use App\Marketplace\States;
use App\Models\DemandForecast;
use App\Models\Item;
use App\Models\Marketplace\SupplyOrder;
use App\Models\Organization;
use App\Models\Product;
use App\Models\StockoutRisk;
use App\Services\ComboStock;
use Illuminate\Support\Carbon;

/**
 * Builds the buy-side picture for one inventory entity.
 *
 * It answers three questions with arithmetic a buyer can audit: how much do I
 * need, when must it arrive, and how confident is that answer. Every input used
 * is returned so a recommendation can be reproduced and explained later.
 *
 * Pure read logic — no database writes except by the caller persisting the result.
 */
class ReplenishmentPlanner
{
    public function __construct(private ComboStock $comboStock) {}

    /**
     * @param  array{cover_days?: int, review_period_days?: int, service_level?: float, lead_time_days?: int, budget_cap?: float|null}  $settings
     * @return array<string, mixed>
     */
    public function plan(string $entityType, int $entityId, array $settings = []): array
    {
        $cover = (int) ($settings['cover_days'] ?? config('marketplace.planning.default_cover_days', 30));
        $review = (int) ($settings['review_period_days'] ?? config('marketplace.planning.default_review_days', 7));
        $serviceLevel = (float) ($settings['service_level'] ?? config('marketplace.planning.default_service_level', 0.95));
        $lead = (int) ($settings['lead_time_days'] ?? 0);
        $budgetCap = isset($settings['budget_cap']) ? (float) $settings['budget_cap'] : null;

        $entity = $this->resolveEntity($entityType, $entityId);
        $orgId = (int) $entity->organization_id;

        $available = $this->effectiveAvailable($entityType, $entity);
        $forecast = $this->forecastSeries($orgId, $entityType, $entityId, $lead + $review + $cover);

        $risk = StockoutRisk::withoutGlobalScope('organization')
            ->where('organization_id', $orgId)
            ->where('entity_type', $entityType)
            ->where('entity_id', $entityId)
            ->first();

        $inbound = $this->inboundWithin($orgId, $entityType, $entityId, now()->addDays($lead + $review + $cover));

        // Fall back to the stored burn rate only when there is no forecast series.
        $daily = $forecast['daily'];
        if ($daily === null && $risk && (float) $risk->daily_burn_rate > 0) {
            $daily = (float) $risk->daily_burn_rate;
            $forecast['source'] = 'stockout_risk_burn';
            $forecast['daily_stddev'] = null;
        }

        $coverageDemand = $daily !== null ? round($daily * ($lead + $review + $cover), 4) : 0.0;
        $safety = $this->safetyBuffer($daily, $forecast['daily_stddev'], $lead + $review + $cover, $serviceLevel, $available);

        $rawNeed = max(0.0, round($coverageDemand + $safety - $available - $inbound, 4));

        $projectedStockout = $this->projectedStockout($available, $forecast['series'], $inbound);

        $confidence = $this->confidence($forecast, $risk);

        return [
            'organization_id' => $orgId,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'entity_name' => $entity->name,
            // The matcher compares offer currency against this, so the plan must
            // always carry it. Leaving it to callers caused a hidden coupling.
            'currency' => (string) (Organization::find($orgId)?->currency ?? 'BDT'),
            'effective_available' => round($available, 4),
            'daily_demand' => $daily !== null ? round($daily, 4) : null,
            'horizon_demand' => $coverageDemand,
            'safety_buffer' => $safety,
            'inbound_qty' => round($inbound, 4),
            'required_qty' => $rawNeed,
            'projected_stockout_on' => $projectedStockout,
            'order_by_date' => $projectedStockout
                ? $projectedStockout->copy()->subDays($lead)->max(now()->startOfDay())
                : null,
            'risk_level' => $this->riskLevel($available, $projectedStockout),
            'lead_time_days' => $lead,
            'review_period_days' => $review,
            'cover_days' => $cover,
            'service_level' => $serviceLevel,
            'budget_cap' => $budgetCap,
            'forecast_model' => $forecast['model'],
            'forecast_generated_at' => $forecast['generated_at'],
            'confidence' => $confidence,
            'inputs' => [
                'forecast_source' => $forecast['source'],
                'forecast_points' => count($forecast['series']),
                'daily_stddev' => $forecast['daily_stddev'],
                'horizon_days' => $lead + $review + $cover,
                'stored_risk' => $risk?->risk_level,
                'stored_days_until_stockout' => $risk?->days_until_stockout,
            ],
        ];
    }

    /**
     * Whole units in a coarse bucket around the forecast. Used by ranking to
     * derive arrival fit without inventing precision the model does not have.
     */
    public function dailyVariance(?float $daily, ?float $stddev): float
    {
        if ($stddev !== null) {
            return $stddev * $stddev;
        }

        // No interval published: treat day-to-day variance as the mean itself
        // (Poisson-like). Clearly labelled as a fallback in `inputs`.
        return $daily !== null && $daily > 0 ? $daily : 0.0;
    }

    private function resolveEntity(string $entityType, int $entityId): Item|Product
    {
        $entity = $entityType === 'item'
            ? Item::withoutGlobalScope('organization')->find($entityId)
            : Product::withoutGlobalScope('organization')->find($entityId);

        if (! $entity) {
            abort(404, 'Inventory entity not found.');
        }

        return $entity;
    }

    private function effectiveAvailable(string $entityType, Item|Product $entity): float
    {
        if ($entityType === 'product' && $entity instanceof Product) {
            return (float) $this->comboStock->effectiveAvailable($entity);
        }

        return $entity instanceof Product ? $entity->available() : (float) $entity->available;
    }

    /**
     * Daily forecast series, indexed by days from today.
     *
     * @return array{series: array<int, float>, daily: float|null, daily_stddev: float|null, model: string|null, generated_at: Carbon|null, source: string}
     */
    private function forecastSeries(int $orgId, string $entityType, int $entityId, int $horizonDays): array
    {
        $rows = DemandForecast::withoutGlobalScope('organization')
            ->where('organization_id', $orgId)
            ->where('entity_type', $entityType)
            ->where('entity_id', $entityId)
            ->whereDate('forecast_date', '>=', now()->toDateString())
            ->orderBy('forecast_date')
            ->limit(max(1, $horizonDays))
            ->get();

        if ($rows->isEmpty()) {
            return [
                'series' => [],
                'daily' => null,
                'daily_stddev' => null,
                'model' => null,
                'generated_at' => null,
                'source' => 'none',
            ];
        }

        $series = [];
        $total = 0.0;
        $variance = 0.0;

        foreach ($rows as $index => $row) {
            $value = max(0.0, (float) $row->predicted_quantity);
            $series[$index + 1] = $value;
            $total += $value;

            $lower = $row->lower_bound !== null ? (float) $row->lower_bound : null;
            $upper = $row->upper_bound !== null ? (float) $row->upper_bound : null;

            if ($lower !== null && $upper !== null) {
                // 95% interval => sigma ≈ (upper-lower)/3.92
                $sigma = max(0.0, ($upper - $lower) / 3.92);
                $variance += $sigma * $sigma;
            }
        }

        $count = count($series);
        $daily = $count > 0 ? $total / $count : null;
        $stddev = $variance > 0 && $count > 0 ? sqrt($variance / $count) : null;

        $latest = $rows->sortByDesc('created_at')->first();

        return [
            'series' => $series,
            'daily' => $daily,
            'daily_stddev' => $stddev,
            'model' => $latest?->model_version,
            'generated_at' => $latest?->created_at,
            'source' => 'demand_forecasts',
        ];
    }

    /** Accepted, not-yet-received supply for the buyer's entity. */
    private function inboundWithin(int $orgId, string $entityType, int $entityId, Carbon $by): float
    {
        $orders = SupplyOrder::where('buyer_organization_id', $orgId)
            ->whereIn('state', [
                States::ORDER_ACCEPTED,
                States::ORDER_RESERVED,
                States::ORDER_PARTIALLY_SHIPPED,
                States::ORDER_SHIPPED,
            ])
            ->where(fn ($q) => $q->whereNull('promised_delivery_date')->orWhereDate('promised_delivery_date', '<=', $by->toDateString()))
            ->with(['lines'])
            ->get();

        $total = 0.0;

        foreach ($orders as $order) {
            foreach ($order->lines as $line) {
                if ((int) $line->offer_id === 0) {
                    continue;
                }

                $offer = $line->offer;
                if (! $offer || $offer->source_type !== $entityType || (int) $offer->source_id !== $entityId) {
                    continue;
                }

                $total += max(0.0, (float) ($line->accepted_qty ?? 0) - (float) $line->received_qty - (float) $line->rejected_qty);
            }
        }

        return round($total, 4);
    }

    private function safetyBuffer(?float $daily, ?float $stddev, int $horizonDays, float $serviceLevel, float $available): float
    {
        $fixed = 0.0; // a literal buyer-set buffer is applied by the caller's rule

        $variance = $this->dailyVariance($daily, $stddev) * max(1, $horizonDays);
        $z = $this->zScore($serviceLevel);

        return round(max($fixed, $z * sqrt(max(0.0, $variance))), 4);
    }

    /** Inverse normal CDF approximation (Abramowitz & Stegun 26.2.23). */
    public function zScore(float $serviceLevel): float
    {
        $p = min(max($serviceLevel, 0.5), 0.9999);

        // Only the upper tail matters for a service level; use a rational
        // approximation that is accurate to ~1e-4 over the usable range.
        $t = sqrt(-2 * log(1 - $p));
        $c0 = 2.515517;
        $c1 = 0.802853;
        $c2 = 0.010328;
        $d1 = 1.432788;
        $d2 = 0.189269;
        $d3 = 0.001308;

        return round($t - ($c0 + $c1 * $t + $c2 * $t * $t) / (1 + $d1 * $t + $d2 * $t * $t + $d3 * $t * $t * $t), 4);
    }

    /**
     * First date cumulative forecast demand plus inbound consumption pushes stock
     * below zero.
     *
     * @param  array<int, float>  $series
     */
    private function projectedStockout(float $available, array $series, float $inbound): ?Carbon
    {
        if ($series === []) {
            return null;
        }

        $stock = $available + $inbound;
        $day = 0;

        foreach ($series as $offset => $demand) {
            $day = (int) $offset;
            $stock -= $demand;

            if ($stock < 0) {
                return now()->addDays($day)->startOfDay();
            }
        }

        return null;
    }

    private function riskLevel(float $available, ?Carbon $stockout): string
    {
        if ($available <= 0) {
            return 'critical';
        }

        if ($stockout) {
            $days = now()->startOfDay()->diffInDays($stockout, false);

            // A stockout a week out is still a buying decision today: the order
            // must ship before then. Only a comfortable runway is "healthy".
            return match (true) {
                $days < 7 => 'critical',
                $days <= 14 => 'warning',
                default => 'healthy',
            };
        }

        return 'healthy';
    }

    private function confidence(array $forecast, ?StockoutRisk $risk): string
    {
        if ($forecast['source'] === 'none') {
            return 'unknown';
        }

        $points = count($forecast['series']);
        $age = $forecast['generated_at'] ? $forecast['generated_at']->diffInHours(now()) : null;

        if ($points >= 14 && $age !== null && $age <= 72 && $forecast['daily_stddev'] !== null) {
            return 'high';
        }

        if ($points >= 7 && $age !== null && $age <= 168) {
            return 'medium';
        }

        return 'low';
    }
}
