<?php

namespace Tests\Feature\Concerns;

use App\Marketplace\States;
use App\Models\Item;
use App\Models\Marketplace\SupplyOffer;
use App\Models\Organization;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A test fixture with two independent businesses plus a QA tenant.
 *
 * Every marketplace test builds parties through here so the isolation rules are
 * exercised against the same shape the product uses.
 */
trait BuildsMarketplaceParties
{
    protected Organization $sellerA;

    protected Organization $sellerB;

    protected Organization $buyer;

    protected Organization $qa;

    protected User $sellerAUser;

    protected User $sellerBUser;

    protected User $buyerUser;

    protected function buildParties(): void
    {
        $this->sellerA = Organization::create(['name' => 'Alpha Leather', 'currency' => 'BDT', 'whatsapp_number' => '8801711111111', 'whatsapp_visibility' => States::WHATSAPP_PUBLIC]);
        $this->sellerB = Organization::create(['name' => 'Bravo Goods', 'currency' => 'BDT']);
        $this->buyer = Organization::create(['name' => 'Northern Traders', 'currency' => 'BDT']);
        $this->qa = Organization::create(['name' => 'QA Tenant', 'currency' => 'BDT', 'is_qa' => true]);

        $this->sellerAUser = $this->user($this->sellerA, 'admin-a@test.local');
        $this->sellerBUser = $this->user($this->sellerB, 'admin-b@test.local');
        $this->buyerUser = $this->user($this->buyer, 'buyer@test.local');
    }

    protected function user(Organization $org, string $email, string $role = 'admin'): User
    {
        return User::create([
            'organization_id' => $org->id,
            'name' => $org->name.' Owner',
            'email' => $email,
            'password' => 'password123',
            'role' => $role,
            'is_active' => true,
        ]);
    }

    protected function product(Organization $org, string $name, float $onHand = 100, float $cost = 10): Product
    {
        return Product::create([
            'organization_id' => $org->id,
            'name' => $name,
            'sku' => strtoupper(str_replace(' ', '-', $name)).'-'.$org->id,
            'source' => 'manual',
            'quantity_on_hand' => $onHand,
            'cost' => $cost,
            'price' => $cost * 2,
            'is_active' => true,
        ]);
    }

    protected function item(Organization $org, string $name, float $onHand = 100, float $cost = 5): Item
    {
        return Item::create([
            'organization_id' => $org->id,
            'name' => $name,
            'sku' => strtoupper(str_replace(' ', '-', $name)).'-'.$org->id,
            'unit' => 'pcs',
            'cost_price' => $cost,
            'quantity_on_hand' => $onHand,
        ]);
    }

    protected function publishedOffer(Organization $seller, Product|Item $source, array $overrides = []): SupplyOffer
    {
        return SupplyOffer::create(array_merge([
            'seller_organization_id' => $seller->id,
            'source_type' => $source instanceof Product ? 'product' : 'item',
            'source_id' => $source->id,
            'title' => $source->name,
            'unit' => $source instanceof Item ? $source->unit : 'pcs',
            'currency' => $seller->currency,
            'unit_price' => 25,
            'min_order_qty' => 1,
            'order_multiple' => 1,
            'lead_time_days' => 3,
            'shipping_charge' => 0,
            'availability_visibility' => States::AVAILABILITY_EXACT,
            'state' => States::OFFER_PUBLISHED,
            'published_at' => now(),
        ], $overrides));
    }
}
