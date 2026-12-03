<?php

namespace Tests\Feature;

use App\Marketplace\States;
use App\Models\DemandForecast;
use App\Models\Item;
use App\Models\StockoutRisk;
use App\Services\Marketplace\ReplenishmentPlanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsMarketplaceParties;
use Tests\TestCase;

/**
 * The buy-side arithmetic. Every assertion here is a number a buyer could be
 * shown, so the tests pin the formula rather than just "it returns something".
 */
class ReplenishmentPlannerTest extends TestCase
{
    use RefreshDatabase, BuildsMarketplaceParties;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildParties();
    }

    private function planner(): ReplenishmentPlanner
    {
        return app(ReplenishmentPlanner::class);
    }

    private function forecast(Item $item, float $daily, int $days = 30, ?float $spread = null): void
    {
        for ($i = 0; $i < $days; $i++) {
            $spread = $spread ?? $daily * 0.2;

            DemandForecast::create([
                'organization_id' => $item->organization_id,
                'entity_type' => 'item',
                'entity_id' => $item->id,
                'forecast_date' => now()->addDays($i)->toDateString(),
                'predicted_quantity' => $daily,
                'lower_bound' => max(0, $daily - $spread),
                'upper_bound' => $daily + $spread,
                'model_version' => 'test-v1',
            ]);
        }
    }

    public function test_plan_without_any_signal_reports_unknown_confidence_and_zero_need(): void
    {
        $item = $this->item($this->buyer, 'Buckle', 100);

        $plan = $this->planner()->plan('item', $item->id);

        $this->assertSame('unknown', $plan['confidence']);
        $this->assertNull($plan['daily_demand']);
        $this->assertSame(0.0, $plan['required_qty']);
    }

    public function test_required_quantity_covers_lead_time_review_and_cover_days(): void
    {
        $item = $this->item($this->buyer, 'Buckle', 0);
        $this->forecast($item, 10.0, 30, 0.0); // zero spread => no safety buffer

        $plan = $this->planner()->plan('item', $item->id, [
            'lead_time_days' => 5,
            'review_period_days' => 5,
            'cover_days' => 20,
            'service_level' => 0.5, // z = 0
        ]);

        // 10/day * (5 + 5 + 20) = 300, minus 0 available.
        $this->assertSame(300.0, round($plan['required_qty'], 4));
        $this->assertSame(10.0, round($plan['daily_demand'], 4));
    }

    public function test_existing_stock_reduces_the_need(): void
    {
        $item = $this->item($this->buyer, 'Buckle', 120);
        $this->forecast($item, 10.0, 30, 0.0);

        $plan = $this->planner()->plan('item', $item->id, [
            'lead_time_days' => 5,
            'review_period_days' => 5,
            'cover_days' => 20,
            'service_level' => 0.5,
        ]);

        $this->assertSame(180.0, round($plan['required_qty'], 4)); // 300 - 120
    }

    public function test_negative_available_increases_the_need(): void
    {
        // Oversold: on-hand is 0 but 40 are already reserved.
        $item = $this->item($this->buyer, 'Buckle', 0);
        $item->forceFill(['quantity_reserved' => 40])->save();

        $this->forecast($item->fresh(), 10.0, 30, 0.0);

        $plan = $this->planner()->plan('item', $item->id, [
            'lead_time_days' => 5,
            'review_period_days' => 5,
            'cover_days' => 20,
            'service_level' => 0.5,
        ]);

        $this->assertSame(-40.0, round($plan['effective_available'], 4));
        $this->assertSame(340.0, round($plan['required_qty'], 4)); // 300 + 40
    }

    public function test_combo_planning_uses_sub_product_availability(): void
    {
        $belt = $this->product($this->buyer, 'Belt', 10);
        $bag = $this->product($this->buyer, 'Bag', 3);
        $combo = $this->product($this->buyer, 'Combo', 0);

        \App\Models\BomLine::create(['organization_id' => $this->buyer->id, 'product_id' => $combo->id, 'component_product_id' => $belt->id, 'component_type' => 'product', 'quantity' => 1, 'item_id' => null]);
        \App\Models\BomLine::create(['organization_id' => $this->buyer->id, 'product_id' => $combo->id, 'component_product_id' => $bag->id, 'component_type' => 'product', 'quantity' => 1, 'item_id' => null]);

        $plan = $this->planner()->plan('product', $combo->id);

        // Same rule as ComboStock: the bag (3) is the bottleneck.
        $this->assertSame(3.0, round($plan['effective_available'], 4));
    }

    public function test_safety_buffer_grows_with_service_level(): void
    {
        $item = $this->item($this->buyer, 'Buckle', 0);
        $this->forecast($item, 10.0, 60, 4.0);

        $low = $this->planner()->plan('item', $item->id, ['service_level' => 0.80, 'lead_time_days' => 3]);
        $high = $this->planner()->plan('item', $item->id, ['service_level' => 0.99, 'lead_time_days' => 3]);

        $this->assertGreaterThan(0, $low['safety_buffer']);
        $this->assertGreaterThan($low['safety_buffer'], $high['safety_buffer']);
    }

    public function test_confidence_drops_when_the_forecast_is_stale(): void
    {
        $item = $this->item($this->buyer, 'Buckle', 5);
        $this->forecast($item, 2.0, 30);

        // Backdate the forecast beyond the "high" window.
        DemandForecast::withoutGlobalScope('organization')
            ->where('entity_id', $item->id)
            ->update(['created_at' => now()->subDays(30), 'updated_at' => now()->subDays(30)]);

        $plan = $this->planner()->plan('item', $item->id);

        $this->assertContains($plan['confidence'], ['low', 'medium']);
    }

    public function test_falls_back_to_stored_burn_rate_when_no_forecast_exists(): void
    {
        $item = $this->item($this->buyer, 'Buckle', 10);

        StockoutRisk::create([
            'organization_id' => $this->buyer->id,
            'entity_type' => 'item',
            'entity_id' => $item->id,
            'current_stock' => 10,
            'daily_burn_rate' => 4,
            'days_until_stockout' => 2.5,
            'risk_level' => 'critical',
            'model_version' => 'legacy',
            'calculated_at' => now(),
        ]);

        $plan = $this->planner()->plan('item', $item->id, ['lead_time_days' => 2, 'review_period_days' => 0, 'cover_days' => 10]);

        $this->assertSame(4.0, round($plan['daily_demand'], 4));
        $this->assertSame('stockout_risk_burn', $plan['inputs']['forecast_source']);
    }

    public function test_projected_stockout_is_reported(): void
    {
        $item = $this->item($this->buyer, 'Buckle', 20);
        $this->forecast($item, 5.0, 30, 0.0);

        $plan = $this->planner()->plan('item', $item->id);

        // 20 units at 5/day runs out on day 4.
        $this->assertNotNull($plan['projected_stockout_on']);
        $this->assertSame('critical', $plan['risk_level']);
    }

    public function test_z_score_is_monotonic_and_sane(): void
    {
        $planner = $this->planner();

        $this->assertEqualsWithDelta(0.0, $planner->zScore(0.5), 0.05);
        $this->assertEqualsWithDelta(1.645, $planner->zScore(0.95), 0.02);
        $this->assertEqualsWithDelta(2.326, $planner->zScore(0.99), 0.02);
        $this->assertGreaterThan($planner->zScore(0.90), $planner->zScore(0.99));
    }

    public function test_plan_never_invents_a_supplier_or_touches_stock(): void
    {
        $item = $this->item($this->buyer, 'Buckle', 100);
        $this->forecast($item, 3.0, 30);

        $before = $item->fresh()->quantity_on_hand;

        $plan = $this->planner()->plan('item', $item->id);

        $this->assertArrayNotHasKey('supplier', $plan);
        $this->assertSame($before, $item->fresh()->quantity_on_hand);
        $this->assertSame(0, \App\Models\ItemMovement::withoutGlobalScope('organization')->count());
    }
}
