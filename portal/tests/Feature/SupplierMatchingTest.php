<?php

namespace Tests\Feature;

use App\Marketplace\States;
use App\Models\Marketplace\ReplenishmentRule;
use App\Models\Marketplace\SupplierProfile;
use App\Services\Marketplace\SupplierMatcher;
use App\Services\Marketplace\SupplierRanker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsMarketplaceParties;
use Tests\TestCase;

class SupplierMatchingTest extends TestCase
{
    use RefreshDatabase, BuildsMarketplaceParties;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildParties();
    }

    private function basePlan(array $overrides = []): array
    {
        return array_merge([
            'entity_type' => 'item',
            'entity_id' => 1,
            'required_qty' => 10.0,
            'currency' => 'BDT',
            'projected_stockout_on' => now()->addDays(10)->startOfDay(),
            'risk_level' => 'warning',
            'budget_cap' => null,
        ], $overrides);
    }

    public function test_offer_below_moq_is_raised_and_priced_correctly(): void
    {
        $item = $this->item($this->sellerA, 'Buckle', 500);
        $offer = $this->publishedOffer($this->sellerA, $item, ['min_order_qty' => 25, 'unit_price' => 10]);

        $options = app(SupplierMatcher::class)->options($this->basePlan(), $this->buyer->id);

        $this->assertCount(1, $options);
        $this->assertSame(25.0, $options[0]['quantity']);
        $this->assertSame(250.0, $options[0]['landed_total']);
    }

    public function test_order_multiple_rounds_up(): void
    {
        $item = $this->item($this->sellerA, 'Buckle', 500);
        $this->publishedOffer($this->sellerA, $item, ['order_multiple' => 6, 'unit_price' => 10]);

        $options = app(SupplierMatcher::class)->options($this->basePlan(['required_qty' => 10.0]), $this->buyer->id);

        $this->assertSame(12.0, $options[0]['quantity']); // 10 rounded up to 12
    }

    public function test_max_order_quantity_caps_the_buy(): void
    {
        $item = $this->item($this->sellerA, 'Buckle', 500);
        $this->publishedOffer($this->sellerA, $item, ['max_order_qty' => 8, 'unit_price' => 10]);

        $options = app(SupplierMatcher::class)->options($this->basePlan(['required_qty' => 50.0]), $this->buyer->id);

        $this->assertSame(8.0, $options[0]['quantity']);
    }

    public function test_currency_mismatch_excludes_the_offer(): void
    {
        $item = $this->item($this->sellerA, 'Buckle', 500);
        $this->publishedOffer($this->sellerA, $item, ['currency' => 'USD']);

        $options = app(SupplierMatcher::class)->options($this->basePlan(), $this->buyer->id);

        $this->assertFalse($options[0]['eligible']);
        $this->assertContains('currency_mismatch', $options[0]['rejection_reasons']);
    }

    public function test_budget_cap_excludes_an_expensive_offer(): void
    {
        $item = $this->item($this->sellerA, 'Buckle', 500);
        $this->publishedOffer($this->sellerA, $item, ['unit_price' => 100]);

        $options = app(SupplierMatcher::class)->options($this->basePlan(['budget_cap' => 50.0]), $this->buyer->id);

        $this->assertContains('over_budget', $options[0]['rejection_reasons']);
    }

    public function test_late_offer_is_flagged_but_still_eligible(): void
    {
        $item = $this->item($this->sellerA, 'Buckle', 500);
        $this->publishedOffer($this->sellerA, $item, ['lead_time_days' => 60]);

        $options = app(SupplierMatcher::class)->options($this->basePlan(), $this->buyer->id);

        // A late arrival is a warning: hiding it would leave a buyer with nothing
        // to compare when every supplier is late.
        $this->assertFalse($options[0]['arrives_in_time']);
        $this->assertTrue($options[0]['eligible']);
        $this->assertNotContains('arrives_late', $options[0]['rejection_reasons']);
    }

    public function test_out_of_stock_offer_is_excluded(): void
    {
        $item = $this->item($this->sellerA, 'Buckle', 0);
        $this->publishedOffer($this->sellerA, $item);

        $options = app(SupplierMatcher::class)->options($this->basePlan(), $this->buyer->id);

        $this->assertContains('no_stock', $options[0]['rejection_reasons']);
    }

    public function test_discontinued_source_is_excluded(): void
    {
        $item = $this->item($this->sellerA, 'Buckle', 500);
        $item->forceFill(['is_discontinued' => true])->save();
        $this->publishedOffer($this->sellerA, $item);

        $options = app(SupplierMatcher::class)->options($this->basePlan(), $this->buyer->id);

        $this->assertContains('source_unavailable', $options[0]['rejection_reasons']);
    }

    public function test_ranker_prefers_cheaper_landed_cost(): void
    {
        $cheap = $this->item($this->sellerA, 'Cheap', 500);
        $dear = $this->item($this->sellerB, 'Dear', 500);

        $this->publishedOffer($this->sellerA, $cheap, ['unit_price' => 10, 'lead_time_days' => 5]);
        $this->publishedOffer($this->sellerB, $dear, ['unit_price' => 40, 'lead_time_days' => 5]);

        $options = app(SupplierMatcher::class)->options($this->basePlan(), $this->buyer->id);
        $ranked = app(SupplierRanker::class)->rank($options);

        $this->assertSame($this->sellerA->id, $ranked[0]['seller_organization_id']);
        $this->assertSame(1, $ranked[0]['rank']);
    }

    public function test_ranker_never_rewards_a_single_five_star_review_above_evidence(): void
    {
        // Seller B has 20 completed orders with perfect metrics but no reviews.
        // Seller A has exactly one 5-star review and one completed order.
        SupplierProfile::create([
            'organization_id' => $this->sellerB->id,
            'state' => States::PROFILE_PUBLISHED,
            'rating_count' => 0,
            'on_time_rate' => 1.0,
            'fill_rate' => 1.0,
            'completed_order_count' => 20,
        ]);

        SupplierProfile::create([
            'organization_id' => $this->sellerA->id,
            'state' => States::PROFILE_PUBLISHED,
            'rating_count' => 1,
            'rating_average' => 5.0,
            'on_time_rate' => 1.0,
            'fill_rate' => 1.0,
            'completed_order_count' => 1,
        ]);

        $a = $this->item($this->sellerA, 'A Item', 500);
        $b = $this->item($this->sellerB, 'B Item', 500);

        // Identical commercial terms: only evidence differs.
        $this->publishedOffer($this->sellerA, $a, ['unit_price' => 10, 'lead_time_days' => 3]);
        $this->publishedOffer($this->sellerB, $b, ['unit_price' => 10, 'lead_time_days' => 3]);

        $options = app(SupplierMatcher::class)->options($this->basePlan(), $this->buyer->id);
        $ranked = app(SupplierRanker::class)->rank($options);

        $ratingA = collect($ranked)->firstWhere('seller_organization_id', $this->sellerA->id)['score_components']['rating'];
        $ratingB = collect($ranked)->firstWhere('seller_organization_id', $this->sellerB->id)['score_components']['rating'];

        // One review must not beat the neutral prior by any meaningful margin.
        $this->assertLessThan(0.10, $ratingA - $ratingB);
    }

    public function test_ranker_scores_are_bounded_and_explained(): void
    {
        $item = $this->item($this->sellerA, 'Buckle', 500);
        $this->publishedOffer($this->sellerA, $item);

        $options = app(SupplierMatcher::class)->options($this->basePlan(), $this->buyer->id);
        $ranked = app(SupplierRanker::class)->rank($options);

        $this->assertGreaterThanOrEqual(0, $ranked[0]['score']);
        $this->assertLessThanOrEqual(100, $ranked[0]['score']);
        $this->assertArrayHasKey('landed_cost', $ranked[0]['score_components']);
        $this->assertArrayHasKey('reliability', $ranked[0]['score_components']);
        $this->assertArrayHasKey('arrival_fit', $ranked[0]['score_components']);
    }

    public function test_ineligible_offers_are_dropped_from_the_ranking(): void
    {
        $good = $this->item($this->sellerA, 'Good', 500);
        $bad = $this->item($this->sellerB, 'Bad', 0);

        $this->publishedOffer($this->sellerA, $good);
        $this->publishedOffer($this->sellerB, $bad);

        $options = app(SupplierMatcher::class)->options($this->basePlan(), $this->buyer->id);
        $ranked = app(SupplierRanker::class)->rank($options);

        $this->assertCount(1, $ranked);
        $this->assertSame($this->sellerA->id, $ranked[0]['seller_organization_id']);
    }

    public function test_favorite_list_is_a_constraint_not_a_score_boost(): void
    {
        $item = $this->item($this->sellerA, 'Buckle', 500);
        $this->publishedOffer($this->sellerA, $item);

        // Restricting to a different supplier must return nothing at all.
        $options = app(SupplierMatcher::class)->options(
            $this->basePlan(),
            $this->buyer->id,
            [$this->sellerB->id],
            false,
        );

        $this->assertSame([], $options);
    }
}
