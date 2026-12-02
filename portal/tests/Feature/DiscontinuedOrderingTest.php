<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\Organization;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Discontinued rows must sort to the bottom of the list, and that ordering has
 * to happen in the query: both lists are paginated server-side, so a
 * client-side sort would only reorder the current page.
 */
class DiscontinuedOrderingTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::create(['name' => 'Order Org']);
        $this->user = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Owner',
            'email' => 'owner@order.test',
            'password' => 'password123',
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);
    }

    public function test_discontinued_products_sort_to_the_bottom(): void
    {
        // Deliberately named so plain name-ordering puts the discontinued one
        // FIRST ("AAA Discontinued" < "Zebra").
        Product::create(['organization_id' => $this->org->id, 'name' => 'AAA Discontinued', 'sku' => 'A1', 'source' => 'manual', 'is_discontinued' => true]);
        Product::create(['organization_id' => $this->org->id, 'name' => 'Zebra Live', 'sku' => 'Z1', 'source' => 'manual']);

        $names = collect($this->actingAs($this->user)->getJson('/api/products')->json('data'))->pluck('name');

        $this->assertSame(['Zebra Live', 'AAA Discontinued'], $names->all());
    }

    public function test_live_products_keep_name_order_among_themselves(): void
    {
        Product::create(['organization_id' => $this->org->id, 'name' => 'Bravo', 'sku' => 'B', 'source' => 'manual']);
        Product::create(['organization_id' => $this->org->id, 'name' => 'Alpha', 'sku' => 'A', 'source' => 'manual']);

        $names = collect($this->actingAs($this->user)->getJson('/api/products')->json('data'))->pluck('name');

        $this->assertSame(['Alpha', 'Bravo'], $names->all());
    }

    public function test_discontinued_items_sort_to_the_bottom(): void
    {
        Item::create(['organization_id' => $this->org->id, 'name' => 'AAA Discontinued', 'sku' => 'A1', 'unit' => 'pcs', 'cost_price' => 1, 'quantity_on_hand' => 5, 'is_discontinued' => true]);
        Item::create(['organization_id' => $this->org->id, 'name' => 'Zebra Live', 'sku' => 'Z1', 'unit' => 'pcs', 'cost_price' => 1, 'quantity_on_hand' => 5]);

        $names = collect($this->actingAs($this->user)->getJson('/api/items')->json('data'))->pluck('name');

        $this->assertSame(['Zebra Live', 'AAA Discontinued'], $names->all());
    }

    /**
     * The ordering must hold across pages, not just within one.
     */
    public function test_ordering_holds_across_pages(): void
    {
        // Page 1 under plain name order would be all five "A..." rows, three of
        // which are discontinued; with the fix the live ones lead.
        foreach (range(1, 3) as $i) {
            Product::create(['organization_id' => $this->org->id, 'name' => "AAA Disc {$i}", 'sku' => "D{$i}", 'source' => 'manual', 'is_discontinued' => true]);
        }
        foreach (range(1, 2) as $i) {
            Product::create(['organization_id' => $this->org->id, 'name' => "ZZZ Live {$i}", 'sku' => "L{$i}", 'source' => 'manual']);
        }

        $page1 = collect($this->actingAs($this->user)->getJson('/api/products?per_page=2')->json('data'))->pluck('name');
        $page2 = collect($this->actingAs($this->user)->getJson('/api/products?per_page=2&page=2')->json('data'))->pluck('name');
        $page3 = collect($this->actingAs($this->user)->getJson('/api/products?per_page=2&page=3')->json('data'))->pluck('name');

        // Live products occupy the first pages; discontinued only appear after.
        $this->assertSame(['ZZZ Live 1', 'ZZZ Live 2'], $page1->all());
        $this->assertSame(['AAA Disc 1', 'AAA Disc 2'], $page2->all());
        $this->assertSame(['AAA Disc 3'], $page3->all());
    }
}
