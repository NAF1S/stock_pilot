<?php

namespace App\Services\Marketplace;

use App\Marketplace\States;
use App\Models\Marketplace\SupplierProfile;
use App\Models\Marketplace\SupplierReview;
use App\Models\Marketplace\SupplyOrder;
use App\Models\Marketplace\SupplyOrderLine;
use Illuminate\Support\Facades\DB;

/**
 * Recomputes supplier evidence from completed marketplace orders.
 *
 * These are measured facts (was it shipped, was it on time, was it complete),
 * kept separate from star ratings. A supplier with no history shows "new", not a
 * flattering or punishing invented score.
 */
class SupplierMetrics
{
    public function refreshForOrganization(int $organizationId): ?SupplierProfile
    {
        $profile = SupplierProfile::firstOrCreate(
            ['organization_id' => $organizationId],
            ['state' => States::PROFILE_DRAFT],
        );

        $completed = SupplyOrder::where('seller_organization_id', $organizationId)
            ->whereIn('state', [States::ORDER_SHIPPED, States::ORDER_RECEIVED, States::ORDER_COMPLETED])
            ->get();

        $total = $completed->count();

        if ($total === 0) {
            $profile->forceFill([
                'completed_order_count' => 0,
                'on_time_rate' => null,
                'fill_rate' => null,
                'metrics_refreshed_at' => now(),
            ])->save();
        } else {
            $lineCount = 0;
            $lateCount = 0;
            $filled = 0.0;

            foreach ($completed as $order) {
                $lines = $order->lines()->get();
                $lineCount += $lines->count();

                foreach ($lines as $line) {
                    /** @var SupplyOrderLine $line */
                    $accepted = (float) ($line->accepted_qty ?? 0);
                    if ($accepted > 0) {
                        $filled += min(1.0, (float) $line->shipped_qty / $accepted);
                    }
                }

                if ($order->promised_delivery_date
                    && $order->shipments()->whereNotNull('shipped_on')->exists()) {
                    $shippedOn = $order->shipments()->whereNotNull('shipped_on')->max('shipped_on');
                    if ($shippedOn && now()->parse($shippedOn)->greaterThan($order->promised_delivery_date)) {
                        $lateCount++;
                    }
                }
            }

            $profile->forceFill([
                'completed_order_count' => $total,
                'on_time_rate' => round(1 - ($lateCount / max(1, $total)), 4),
                'fill_rate' => $lineCount > 0 ? round($filled / $lineCount, 4) : null,
                'metrics_refreshed_at' => now(),
            ])->save();
        }

        $this->refreshRating($profile);

        return $profile->refresh();
    }

    public function refreshRating(SupplierProfile $profile): void
    {
        $stats = SupplierReview::where('seller_organization_id', $profile->organization_id)
            ->where('state', 'published')
            ->selectRaw('COUNT(*) as cnt, AVG(rating) as avg_rating')
            ->first();

        $profile->forceFill([
            'rating_count' => (int) ($stats->cnt ?? 0),
            'rating_average' => $stats && $stats->avg_rating !== null ? round((float) $stats->avg_rating, 2) : null,
        ])->save();
    }

    /** Bayesian-smoothed star rating for display, in stars (not 0..1). */
    public function bayesianStars(SupplierProfile $profile): ?float
    {
        $m = (float) config('marketplace.reviews.prior_weight', 5);
        $prior = 4.0;

        if ($profile->rating_count === 0 || $profile->rating_average === null) {
            return null; // "New supplier" — do not fabricate a rating
        }

        $v = (float) $profile->rating_count;

        return round(($v / ($v + $m)) * (float) $profile->rating_average + ($m / ($v + $m)) * $prior, 2);
    }
}
