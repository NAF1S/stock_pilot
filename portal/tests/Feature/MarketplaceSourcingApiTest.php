<?php

namespace Tests\Feature;

use App\Marketplace\States;
use App\Models\DemandForecast;
use App\Models\Marketplace\ReplenishmentRule;
use App\Models\Marketplace\SourcingNeed;
use App\Models\Marketplace\SupplyOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsMarketplaceParties;
use Tests\TestCase;

/**
 * The buying surfaces that had no direct coverage: the replenishment queue,
 * plan computation, and rule management (including who may enable auto-send).
 */
class MarketplaceSourcingApiTest extends TestCase
{
    use RefreshDatabase, BuildsMarketplaceParties;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildParties();
    }

    private function risk(int $entityId, string $level = 'critical', float $stock = 0, ?int $orgId = null): void
    {
        \App\Models\StockoutRisk::withoutGlobalScope('organization')->create([
            'organization_id' => $orgId ?? $this->buyer->id,
            'entity_type' => 'item',
            'entity_id' => $entityId,
            'current_stock' => $stock,
            'daily_burn_rate' => 4,
            'days_until_stockout' => 2.5,
            'risk_level' => $level,
            'model_version' => 'test',
            'calculated_at' => now(),
        ]);
    }

    private function forecast(int $entityId, float $daily = 5.0): void
    {
        for ($i = 0; $i < 30; $i++) {
            DemandForecast::create([
                'organization_id' => $this->buyer->id,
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

    public function test_replenishment_queue_lists_the_buyers_risks_only(): void
    {
        $mine = $this->item($this->buyer, 'My Buckle', 0);
        $theirs = $this->item($this->sellerA, 'Their Buckle', 0);

        $this->risk($mine->id);
        $this->risk($theirs->id, orgId: $this->sellerA->id);

        $rows = $this->actingAs($this->buyerUser)->getJson('/api/sourcing/plans')->assertOk()->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame($mine->id, $rows[0]['entity_id']);
        $this->assertSame('critical', $rows[0]['risk_level']);
    }

    public function test_queue_respects_filters(): void
    {
        $critical = $this->item($this->buyer, 'Critical', 0);
        $warning = $this->item($this->buyer, 'Warning', 20);

        $this->risk($critical->id, 'critical');
        $this->risk($warning->id, 'warning');

        $rows = $this->actingAs($this->buyerUser)
            ->getJson('/api/sourcing/plans?risk_level=warning')
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame($warning->id, $rows[0]['entity_id']);
    }

    public function test_compute_returns_ranked_options_and_persists_the_need(): void
    {
        $item = $this->item($this->buyer, 'Buckle', 0);
        $this->forecast($item->id);

        $offer = $this->publishedOffer($this->sellerA, $this->item($this->sellerA, 'Supply Buckle', 500), [
            'unit_price' => 10, 'lead_time_days' => 2,
        ]);

        $response = $this->actingAs($this->buyerUser)
            ->postJson('/api/sourcing/plans/compute', ['entity_type' => 'item', 'entity_id' => $item->id])
            ->assertOk();

        $this->assertGreaterThan(0, $response->json('plan.required_qty'));
        $this->assertNotEmpty($response->json('options'));
        $this->assertSame($offer->public_id, $response->json('options.0.offer_public_id'));

        $this->assertSame(1, SourcingNeed::where('organization_id', $this->buyer->id)->count());
    }

    public function test_compute_rejects_another_organizations_inventory(): void
    {
        $foreign = $this->item($this->sellerA, 'Not Mine', 10);

        $this->actingAs($this->buyerUser)
            ->postJson('/api/sourcing/plans/compute', ['entity_type' => 'item', 'entity_id' => $foreign->id])
            ->assertNotFound();
    }

    public function test_compute_reports_rejected_offers_with_reasons(): void
    {
        $item = $this->item($this->buyer, 'Buckle', 0);
        $this->forecast($item->id);

        // Wrong currency: must be excluded, with a reason.
        $this->publishedOffer($this->sellerA, $this->item($this->sellerA, 'USD Buckle', 500), ['currency' => 'USD']);

        $response = $this->actingAs($this->buyerUser)
            ->postJson('/api/sourcing/plans/compute', ['entity_type' => 'item', 'entity_id' => $item->id])
            ->assertOk();

        $rejected = $response->json('rejected');
        $this->assertNotEmpty($rejected);
        $this->assertContains('currency_mismatch', $rejected[0]['rejection_reasons']);
    }

    public function test_rules_can_be_created_and_default_to_suggest(): void
    {
        $item = $this->item($this->buyer, 'Buckle', 10);

        $rule = $this->actingAs($this->buyerUser)
            ->postJson('/api/sourcing/rules', [
                'entity_type' => 'item',
                'entity_id' => $item->id,
                'cover_days' => 30,
                'review_period_days' => 7,
            ])
            ->assertCreated()
            ->json('rule');

        $this->assertSame('suggest', $rule['mode']);
        $this->assertSame($item->id, $rule['entity_id']);
    }

    public function test_a_second_rule_for_the_same_item_is_rejected(): void
    {
        $item = $this->item($this->buyer, 'Buckle', 10);

        $payload = ['entity_type' => 'item', 'entity_id' => $item->id];

        $this->actingAs($this->buyerUser)->postJson('/api/sourcing/rules', $payload)->assertCreated();
        $this->actingAs($this->buyerUser)->postJson('/api/sourcing/rules', $payload)->assertStatus(422);
    }

    public function test_only_an_admin_can_set_a_rule_to_auto(): void
    {
        $manager = $this->user($this->buyer, 'manager@test.local', 'manager');
        $item = $this->item($this->buyer, 'Buckle', 10);

        ReplenishmentRule::create([
            'organization_id' => $this->buyer->id,
            'entity_type' => 'item',
            'entity_id' => $item->id,
            'mode' => States::RULE_SUGGEST,
        ]);

        $rule = ReplenishmentRule::firstOrFail();

        $this->actingAs($manager)
            ->putJson('/api/sourcing/rules/'.$rule->id, ['mode' => States::RULE_AUTO])
            ->assertForbidden();

        $this->actingAs($this->buyerUser)
            ->putJson('/api/sourcing/rules/'.$rule->id, ['mode' => States::RULE_AUTO])
            ->assertOk()
            ->assertJsonPath('rule.mode', States::RULE_AUTO);
    }

    public function test_pause_all_stops_every_rule(): void
    {
        $item = $this->item($this->buyer, 'Buckle', 10);

        ReplenishmentRule::create([
            'organization_id' => $this->buyer->id,
            'entity_type' => 'item',
            'entity_id' => $item->id,
            'mode' => States::RULE_AUTO,
            'paused' => false,
        ]);

        $this->actingAs($this->buyerUser)->postJson('/api/sourcing/rules/pause-all')->assertOk();

        $this->assertTrue((bool) ReplenishmentRule::firstOrFail()->paused);
    }

    public function test_preview_never_creates_an_order(): void
    {
        $item = $this->item($this->buyer, 'Buckle', 0);
        $this->forecast($item->id);
        $this->publishedOffer($this->sellerA, $this->item($this->sellerA, 'Supply', 500));

        $rule = ReplenishmentRule::create([
            'organization_id' => $this->buyer->id,
            'entity_type' => 'item',
            'entity_id' => $item->id,
            'mode' => States::RULE_AUTO,
        ]);

        $this->actingAs($this->buyerUser)
            ->postJson('/api/sourcing/rules/'.$rule->id.'/preview')
            ->assertOk();

        $this->assertSame(0, SupplyOrder::count());
    }

    public function test_a_manager_cannot_delete_a_rule(): void
    {
        $manager = $this->user($this->buyer, 'manager2@test.local', 'manager');
        $item = $this->item($this->buyer, 'Buckle', 10);

        $rule = ReplenishmentRule::create([
            'organization_id' => $this->buyer->id,
            'entity_type' => 'item',
            'entity_id' => $item->id,
        ]);

        $this->actingAs($manager)
            ->deleteJson('/api/sourcing/rules/'.$rule->id)
            ->assertForbidden();
    }
}
