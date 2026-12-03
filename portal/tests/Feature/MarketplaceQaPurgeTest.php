<?php

namespace Tests\Feature;

use App\Marketplace\States;
use App\Models\Item;
use App\Models\Marketplace\SupplyOffer;
use App\Models\Marketplace\SupplyOrder;
use App\Models\Organization;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsMarketplaceParties;
use Tests\TestCase;

/**
 * The purge command is the only code in the app that deletes tenant data, so its
 * refusals matter more than its deletions.
 */
class MarketplaceQaPurgeTest extends TestCase
{
    use RefreshDatabase, BuildsMarketplaceParties;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildParties();
    }

    public function test_it_refuses_an_organization_that_is_not_flagged_qa(): void
    {
        // sellerA is a normal tenant.
        $this->artisan('marketplace:purge-qa-tenant', ['--org' => $this->sellerA->id, '--confirm' => true])
            ->assertFailed();

        $this->assertNotNull(Organization::find($this->sellerA->id), 'a real tenant must survive');
    }

    public function test_it_refuses_without_an_org_option(): void
    {
        $this->artisan('marketplace:purge-qa-tenant', ['--confirm' => true])->assertFailed();
    }

    public function test_it_refuses_a_missing_organization(): void
    {
        $this->artisan('marketplace:purge-qa-tenant', ['--org' => 99999, '--confirm' => true])->assertFailed();
    }

    public function test_dry_run_reports_but_deletes_nothing(): void
    {
        $qa = $this->qaTenantWithData();
        $itemCount = Item::withoutGlobalScope('organization')->where('organization_id', $qa->id)->count();

        $this->artisan('marketplace:purge-qa-tenant', ['--org' => $qa->id])->assertSuccessful();

        $this->assertNotNull(Organization::find($qa->id), 'dry run must not delete');
        $this->assertSame($itemCount, Item::withoutGlobalScope('organization')->where('organization_id', $qa->id)->count());
    }

    public function test_confirm_deletes_the_qa_tenant_and_its_rows(): void
    {
        $qa = $this->qaTenantWithData();

        $this->artisan('marketplace:purge-qa-tenant', ['--org' => $qa->id, '--confirm' => true])->assertSuccessful();

        $this->assertNull(Organization::find($qa->id));
        $this->assertSame(0, Item::withoutGlobalScope('organization')->where('organization_id', $qa->id)->count());
        $this->assertSame(0, Product::withoutGlobalScope('organization')->where('organization_id', $qa->id)->count());
        $this->assertSame(0, SupplyOffer::where('seller_organization_id', $qa->id)->count());
        $this->assertSame(0, SupplyOrder::where('buyer_organization_id', $qa->id)->orWhere('seller_organization_id', $qa->id)->count());
    }

    public function test_purging_one_qa_tenant_leaves_real_tenants_untouched(): void
    {
        $qa = $this->qaTenantWithData();

        $sellerItem = $this->item($this->sellerA, 'Real Item', 50);
        $buyerItemCount = Item::withoutGlobalScope('organization')->where('organization_id', $this->buyer->id)->count();

        $this->artisan('marketplace:purge-qa-tenant', ['--org' => $qa->id, '--confirm' => true])->assertSuccessful();

        $this->assertNotNull(Organization::find($this->sellerA->id));
        $this->assertNotNull(Item::withoutGlobalScope('organization')->find($sellerItem->id));
        $this->assertSame($buyerItemCount, Item::withoutGlobalScope('organization')->where('organization_id', $this->buyer->id)->count());
    }

    private function qaTenantWithData(): Organization
    {
        $qa = Organization::create(['name' => 'QA Purge Target', 'currency' => 'BDT']);
        $qa->forceFill(['is_qa' => true, 'status' => Organization::STATUS_ACTIVE])->save();

        $item = Item::withoutGlobalScope('organization')->create([
            'organization_id' => $qa->id, 'name' => 'QA Item', 'sku' => 'QA-1', 'unit' => 'pcs',
            'cost_price' => 5, 'quantity_on_hand' => 10,
        ]);

        Product::withoutGlobalScope('organization')->create([
            'organization_id' => $qa->id, 'name' => 'QA Product', 'sku' => 'QA-P', 'source' => 'manual',
            'quantity_on_hand' => 3, 'price' => 10, 'is_active' => true,
        ]);

        SupplyOffer::create([
            'seller_organization_id' => $qa->id, 'source_type' => 'item', 'source_id' => $item->id,
            'title' => 'QA Offer', 'unit' => 'pcs', 'currency' => 'BDT', 'unit_price' => 10,
            'state' => States::OFFER_PUBLISHED, 'published_at' => now(),
        ]);

        return $qa;
    }
}
