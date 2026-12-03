<?php

namespace Tests\Feature;

use App\Marketplace\States;
use App\Models\DemandForecast;
use App\Models\Marketplace\ReplenishmentRule;
use App\Models\Marketplace\SupplyOrder;
use App\Services\Marketplace\ReplenishmentAutomation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsMarketplaceParties;
use Tests\TestCase;

/**
 * Guarded automation.
 *
 * The important property is not "it sends an order" — it is that a machine
 * cannot spend money unless every configured limit passes, and that a blocked
 * run explains itself. Automation is disabled by default in config, so each
 * test that expects a send explicitly turns it on.
 */
class ReplenishmentAutomationTest extends TestCase
{
    use RefreshDatabase, BuildsMarketplaceParties;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildParties();
    }

    private function automation(): ReplenishmentAutomation
    {
        return app(ReplenishmentAutomation::class);
    }

    private function forecastFor(int $orgId, int $entityId, float $daily = 5.0, int $days = 30): void
    {
        for ($i = 0; $i < $days; $i++) {
            DemandForecast::create([
                'organization_id' => $orgId,
                'entity_type' => 'item',
                'entity_id' => $entityId,
                'forecast_date' => now()->addDays($i)->toDateString(),
                'predicted_quantity' => $daily,
                'lower_bound' => $daily * 0.8,
                'upper_bound' => $daily * 1.2,
                'model_version' => 'test-v1',
            ]);
        }
    }

    private function rule(array $overrides = []): ReplenishmentRule
    {
        $item = $overrides['item'] ?? $this->item($this->buyer, 'Buckle', 0);
        unset($overrides['item']);

        $this->forecastFor($this->buyer->id, $item->id);

        return ReplenishmentRule::create(array_merge([
            'organization_id' => $this->buyer->id,
            'entity_type' => 'item',
            'entity_id' => $item->id,
            'mode' => States::RULE_AUTO,
            'supplier_ids' => [$this->sellerA->id],
            'allow_fallback_supplier' => false,
            'cover_days' => 30,
            'review_period_days' => 7,
            'service_level' => 0.95,
            'min_hours_between_requests' => 24,
            'forecast_max_age_hours' => 72,
            'require_fresh_forecast' => true,
            'paused' => false,
        ], $overrides));
    }

    private function enableAutomation(bool $on = true): void
    {
        config(['marketplace.enabled_automation' => $on]);
    }

    private function offeringItem(array $overrides = []): \App\Models\Item
    {
        $item = $this->item($this->sellerA, 'Buckle', 500);
        $this->publishedOffer($this->sellerA, $item, array_merge(['unit_price' => 10, 'lead_time_days' => 3], $overrides));

        return $item;
    }

    public function test_automation_is_off_by_default_and_blocks_even_a_perfect_rule(): void
    {
        $this->offeringItem();
        $rule = $this->rule();

        $run = $this->automation()->run($rule, 'tick-1');

        $this->assertSame(States::RUN_BLOCKED, $run->outcome);
        $this->assertContains('automation_disabled', $run->reason_codes);
        $this->assertSame(0, SupplyOrder::count());
    }

    public function test_all_limits_passing_sends_exactly_one_request(): void
    {
        $this->enableAutomation();
        $this->offeringItem();
        $rule = $this->rule(['max_order_budget' => 100000, 'max_unit_price' => 50]);

        $run = $this->automation()->run($rule, 'tick-pass');

        $this->assertSame(States::RUN_SENT, $run->outcome, 'blocked by: '.implode(',', $run->reason_codes ?? []));
        $this->assertSame(1, SupplyOrder::count());
        $this->assertSame('rule', SupplyOrder::first()->origin);
        $this->assertSame($rule->id, SupplyOrder::first()->replenishment_rule_id);

        // A request, not an acceptance: nothing is reserved yet.
        $this->assertSame(States::ORDER_REQUESTED, SupplyOrder::first()->state);
    }

    public function test_the_same_trigger_key_cannot_send_twice(): void
    {
        $this->enableAutomation();
        $this->offeringItem();
        $rule = $this->rule();

        $first = $this->automation()->run($rule, 'same-tick');
        $second = $this->automation()->run($rule, 'same-tick');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, SupplyOrder::count());
    }

    public function test_unit_price_cap_blocks_the_send(): void
    {
        $this->enableAutomation();
        $this->offeringItem(['unit_price' => 100]);
        $rule = $this->rule(['max_unit_price' => 50]);

        $run = $this->automation()->run($rule, 'tick-price');

        $this->assertSame(States::RUN_BLOCKED, $run->outcome);
        $this->assertContains('unit_price_over_cap', $run->reason_codes);
        $this->assertSame(0, SupplyOrder::count());
    }

    public function test_order_budget_blocks_the_send(): void
    {
        $this->enableAutomation();
        $this->offeringItem(['unit_price' => 10]);
        $rule = $this->rule(['max_order_budget' => 5]);

        $run = $this->automation()->run($rule, 'tick-budget');

        $this->assertContains('order_budget_exceeded', $run->reason_codes);
        $this->assertSame(0, SupplyOrder::count());
    }

    public function test_quantity_cap_blocks_the_send(): void
    {
        $this->enableAutomation();
        $this->offeringItem();
        $rule = $this->rule(['max_order_qty' => 2]);

        $run = $this->automation()->run($rule, 'tick-qty');

        $this->assertContains('quantity_over_cap', $run->reason_codes);
    }

    public function test_lead_time_longer_than_allowed_blocks_the_send(): void
    {
        $this->enableAutomation();
        $this->offeringItem(['lead_time_days' => 30]);
        $rule = $this->rule(['max_lead_time_days' => 5]);

        $run = $this->automation()->run($rule, 'tick-lead');

        $this->assertContains('lead_time_too_long', $run->reason_codes);
    }

    public function test_missing_forecast_blocks_a_rule_that_requires_a_fresh_one(): void
    {
        $this->enableAutomation();
        $this->offeringItem();

        $item = $this->item($this->buyer, 'No Forecast', 0);

        $rule = ReplenishmentRule::create([
            'organization_id' => $this->buyer->id,
            'entity_type' => 'item',
            'entity_id' => $item->id,
            'mode' => States::RULE_AUTO,
            'supplier_ids' => [$this->sellerA->id],
            'cover_days' => 30,
            'min_hours_between_requests' => 24,
            'require_fresh_forecast' => true,
        ]);

        $run = $this->automation()->run($rule, 'tick-nofc');

        $this->assertContains('forecast_missing', $run->reason_codes);
        $this->assertSame(0, SupplyOrder::count());
    }

    public function test_no_need_blocks_the_send(): void
    {
        $this->enableAutomation();
        $this->offeringItem();

        // Plenty of stock: the plan computes zero need.
        $item = $this->item($this->buyer, 'Well Stocked', 100000);
        $this->forecastFor($this->buyer->id, $item->id, 1.0);

        $rule = ReplenishmentRule::create([
            'organization_id' => $this->buyer->id,
            'entity_type' => 'item',
            'entity_id' => $item->id,
            'mode' => States::RULE_AUTO,
            'supplier_ids' => [$this->sellerA->id],
            'cover_days' => 30,
            'min_hours_between_requests' => 24,
            'require_fresh_forecast' => true,
        ]);

        $run = $this->automation()->run($rule, 'tick-noneed');

        $this->assertContains('no_need', $run->reason_codes);
    }

    public function test_paused_rule_never_sends(): void
    {
        $this->enableAutomation();
        $this->offeringItem();
        $rule = $this->rule(['paused' => true]);

        $run = $this->automation()->run($rule, 'tick-paused');

        $this->assertContains('rule_paused', $run->reason_codes);
        $this->assertSame(0, SupplyOrder::count());
    }

    public function test_suggest_mode_prepares_a_draft_and_sends_nothing(): void
    {
        $this->enableAutomation();
        $this->offeringItem();
        $rule = $this->rule(['mode' => States::RULE_SUGGEST]);

        $run = $this->automation()->run($rule, 'tick-suggest');

        $this->assertSame(States::RUN_DRAFT, $run->outcome);
        $this->assertSame(0, SupplyOrder::count());
    }

    public function test_an_open_request_blocks_a_second_automated_send(): void
    {
        $this->enableAutomation();
        $this->offeringItem();
        $rule = $this->rule();

        $this->automation()->run($rule, 'tick-a');

        // New tick: the previous request is still open.
        $run = $this->automation()->run($rule->fresh(), 'tick-b');

        $this->assertContains('open_request_exists', $run->reason_codes);
        $this->assertSame(1, SupplyOrder::count());
    }

    public function test_cooldown_blocks_a_rerun_inside_the_window(): void
    {
        $this->enableAutomation();
        $this->offeringItem();
        $rule = $this->rule(['min_hours_between_requests' => 24]);

        $this->automation()->run($rule, 'tick-x');

        // Simulate the previous order no longer being open, but the cooldown active.
        SupplyOrder::query()->update(['state' => States::ORDER_CANCELLED]);
        $rule->forceFill(['last_run_at' => now()->subHour()])->save();

        $run = $this->automation()->run($rule->fresh(), 'tick-y');

        $this->assertContains('cooldown_active', $run->reason_codes);
    }

    public function test_rolling_spend_cap_blocks_the_send(): void
    {
        $this->enableAutomation();
        $this->offeringItem();
        $rule = $this->rule(['max_rolling_spend' => 1]);

        // An earlier order already consumed the budget.
        SupplyOrder::create([
            'buyer_organization_id' => $this->buyer->id,
            'seller_organization_id' => $this->sellerA->id,
            'state' => States::ORDER_COMPLETED,
            'currency' => 'BDT',
            'total' => 500,
            'subtotal' => 500,
        ]);

        $run = $this->automation()->run($rule, 'tick-spend');

        $this->assertContains('rolling_spend_exceeded', $run->reason_codes);
    }

    public function test_fallback_is_never_used_when_the_buyer_forbids_it(): void
    {
        $this->enableAutomation();

        // Only seller B lists the item, but the rule names seller A and forbids fallback.
        $item = $this->item($this->sellerB, 'Other Buckle', 500);
        $this->publishedOffer($this->sellerB, $item);

        $buyerItem = $this->item($this->buyer, 'Buckle', 0);
        $this->forecastFor($this->buyer->id, $buyerItem->id);

        $rule = ReplenishmentRule::create([
            'organization_id' => $this->buyer->id,
            'entity_type' => 'item',
            'entity_id' => $buyerItem->id,
            'mode' => States::RULE_AUTO,
            'supplier_ids' => [$this->sellerA->id],
            'allow_fallback_supplier' => false,
            'cover_days' => 30,
            'min_hours_between_requests' => 24,
            'require_fresh_forecast' => true,
        ]);

        $preview = $this->automation()->preview($rule);

        $this->assertSame([], $preview['options'], 'automation must not substitute an unapproved supplier');
    }

    public function test_dry_run_records_a_preview_and_creates_no_order(): void
    {
        $this->enableAutomation();
        $this->offeringItem();
        $rule = $this->rule();

        $run = $this->automation()->run($rule, 'tick-preview', dryRun: true);

        $this->assertSame(States::RUN_PREVIEW, $run->outcome);
        $this->assertSame(0, SupplyOrder::count());
    }

    public function test_blocked_runs_explain_themselves(): void
    {
        $this->enableAutomation();
        $this->offeringItem(['unit_price' => 100]);
        $rule = $this->rule(['max_unit_price' => 10]);

        $run = $this->automation()->run($rule, 'tick-explain');

        $this->assertNotEmpty($run->reason_codes);
        $this->assertArrayHasKey('plan', $run->input_snapshot);
        $this->assertArrayHasKey('best', $run->input_snapshot);
    }

    public function test_automation_cannot_be_enabled_for_a_held_buyer(): void
    {
        $this->enableAutomation();
        $this->offeringItem();
        $rule = $this->rule();

        $this->buyer->forceFill(['status' => 'on_hold'])->save();

        $run = $this->automation()->run($rule, 'tick-held');

        $this->assertContains('buyer_inactive', $run->reason_codes);
        $this->assertSame(0, SupplyOrder::count());
    }

    public function test_automation_never_accepts_or_receives_on_its_own(): void
    {
        $this->enableAutomation();
        $this->offeringItem();
        $rule = $this->rule();

        $this->automation()->run($rule, 'tick-safe');

        $order = SupplyOrder::firstOrFail();
        $this->assertSame(States::ORDER_REQUESTED, $order->state);
        $this->assertSame(States::PAYMENT_UNRECORDED, $order->payment_state);
        $this->assertSame(States::RECEIPT_NONE, $order->receipt_state);
        $this->assertSame(0, \App\Models\ItemMovement::withoutGlobalScope('organization')->count());
    }
}
