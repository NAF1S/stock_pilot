<?php

namespace Tests\Feature;

use App\Models\BomLine;
use App\Models\Item;
use App\Models\ItemMovement;
use App\Models\Organization;
use App\Models\Product;
use App\Models\StoreConnection;
use App\Models\WebhookEvent;
use App\Services\ComboStock;
use App\Services\InventoryEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ComboStockTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private StoreConnection $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::create(['name' => 'Combo Org']);
        $this->store = StoreConnection::create([
            'organization_id' => $this->org->id,
            'name' => 'Store',
            'store_url' => 'https://combo.test',
            'api_key' => 'combo_key',
            'api_secret' => 'secret_'.str_repeat('b', 40),
        ]);
    }

    // ------------------------------------------------------------ builders

    private function item(string $name, float $onHand, float $cost = 10): Item
    {
        return Item::create([
            'organization_id' => $this->org->id,
            'name' => $name,
            'sku' => strtoupper(str_replace(' ', '-', $name)),
            'unit' => 'pcs',
            'cost_price' => $cost,
            'quantity_on_hand' => $onHand,
        ]);
    }

    private function product(string $name, float $onHand = 0, float $cost = 0): Product
    {
        return Product::create([
            'organization_id' => $this->org->id,
            'name' => $name,
            'sku' => strtoupper(str_replace(' ', '-', $name)),
            'source' => 'manual',
            'quantity_on_hand' => $onHand,
            'cost' => $cost,
        ]);
    }

    private function addItemLine(Product $product, Item $item, float $qty): BomLine
    {
        return BomLine::create([
            'organization_id' => $this->org->id,
            'product_id' => $product->id,
            'item_id' => $item->id,
            'component_type' => 'item',
            'quantity' => $qty,
        ]);
    }

    private function addProductLine(Product $product, Product $component, float $qty): BomLine
    {
        return BomLine::create([
            'organization_id' => $this->org->id,
            'product_id' => $product->id,
            'component_product_id' => $component->id,
            'component_type' => 'product',
            'quantity' => $qty,
        ]);
    }

    private function svc(): ComboStock
    {
        return app(ComboStock::class);
    }

    // ------------------------------------------- the core: sub-products only

    public function test_combo_is_limited_by_the_lowest_sub_product_stock(): void
    {
        $belt = $this->product('Belt', 10);
        $bag = $this->product('Money Bag', 3);   // the bottleneck
        $wallet = $this->product('Wallet', 50);

        $combo = $this->product('Combo');
        $this->addProductLine($combo, $belt, 1);
        $this->addProductLine($combo, $bag, 1);
        $this->addProductLine($combo, $wallet, 1);

        $this->assertSame(3.0, $this->svc()->sellable($combo));
    }

    /**
     * The reason this change exists: a packing item being oversold must not
     * make every combo look unsellable.
     */
    public function test_negative_item_stock_does_not_limit_the_combo(): void
    {
        $belt = $this->product('Belt', 5);
        $bag = $this->product('Money Bag', 2);

        $combo = $this->product('Combo');
        $this->addProductLine($combo, $belt, 1);
        $this->addProductLine($combo, $bag, 1);

        // Packaging exactly as it appears in production: oversold.
        $this->addItemLine($combo, $this->item('Thank you Card', -35), 2);
        $this->addItemLine($combo, $this->item('Warrenty Card', -26), 2);
        $this->addItemLine($combo, $this->item('Courier poly', 166), 1);

        // Limited by Money Bag (2), not by the negative cards.
        $this->assertSame(2.0, $this->svc()->sellable($combo));
    }

    public function test_item_only_recipe_is_not_a_combo(): void
    {
        $belt = $this->product('Belt', 5);
        $this->addItemLine($belt, $this->item('Leather', 20), 1);
        $this->addItemLine($belt, $this->item('Buckle', 20), 1);

        // Not a combo → no derived figure; own stock is what counts.
        $this->assertNull($this->svc()->sellable($belt));
        $this->assertFalse($this->svc()->isCombo($belt));
        $this->assertSame(5.0, $this->svc()->effectiveAvailable($belt));
    }

    public function test_item_only_recipe_is_not_gated_by_negative_items(): void
    {
        $belt = $this->product('Belt', 5);
        $this->addItemLine($belt, $this->item('Thank you Card', -35), 1);

        // Even though its packaging is negative, a non-combo shows its own stock.
        $this->assertSame(5.0, $this->svc()->effectiveAvailable($belt));
    }

    public function test_quantity_divides_sub_product_stock(): void
    {
        $wallet = $this->product('Wallet', 10);
        $twin = $this->product('Twin Pack Base', 100);

        $combo = $this->product('Combo');
        $this->addProductLine($combo, $wallet, 1);
        $this->addProductLine($combo, $twin, 2); // 2 per combo → 50

        $this->assertSame(10.0, $this->svc()->sellable($combo));
    }

    public function test_sellable_is_whole_combos_only(): void
    {
        $a = $this->product('A', 7);
        $b = $this->product('B', 3);

        $combo = $this->product('Combo');
        $this->addProductLine($combo, $a, 2); // 7/2 = 3.5 → 3
        $this->addProductLine($combo, $b, 1); // 3

        $this->assertSame(3.0, $this->svc()->sellable($combo));
    }

    public function test_reserved_sub_product_stock_reduces_sellable_combos(): void
    {
        $a = $this->product('A', 10);
        $b = $this->product('B', 10);
        $a->update(['quantity_reserved' => 8]); // only 2 really free

        $combo = $this->product('Combo');
        $this->addProductLine($combo, $a, 1);
        $this->addProductLine($combo, $b, 1);

        $this->assertSame(2.0, $this->svc()->sellable($combo));
    }

    public function test_zero_stock_sub_product_makes_the_combo_unsellable(): void
    {
        $a = $this->product('A', 10);
        $out = $this->product('Out', 0);

        $combo = $this->product('Combo');
        $this->addProductLine($combo, $a, 1);
        $this->addProductLine($combo, $out, 1);

        $this->assertSame(0.0, $this->svc()->sellable($combo));
    }

    public function test_negative_sub_product_stock_never_yields_negative_combos(): void
    {
        $a = $this->product('A', 5);
        $neg = $this->product('Neg', -4);

        $combo = $this->product('Combo');
        $this->addProductLine($combo, $a, 1);
        $this->addProductLine($combo, $neg, 1);

        $this->assertSame(0.0, $this->svc()->sellable($combo));
    }

    // ---------------------------------------------------- nesting

    public function test_nested_combo_is_limited_by_the_inner_combo(): void
    {
        $belt = $this->product('Belt', 100);
        $bag = $this->product('Money Bag', 100);

        // Inner combo: 4 buildable from its own sub-products.
        $partA = $this->product('Part A', 4);
        $partB = $this->product('Part B', 100);
        $inner = $this->product('Inner Kit');
        $this->addProductLine($inner, $partA, 1);
        $this->addProductLine($inner, $partB, 1);

        $combo = $this->product('Outer Combo');
        $this->addProductLine($combo, $inner, 1);
        $this->addProductLine($combo, $belt, 1);
        $this->addProductLine($combo, $bag, 1);

        $this->assertSame(4.0, $this->svc()->sellable($combo));
    }

    public function test_nested_combo_multiplies_by_the_sub_product_quantity(): void
    {
        $partA = $this->product('Part A', 10);
        $inner = $this->product('Inner Kit');
        $this->addProductLine($inner, $partA, 1); // 10 buildable

        $outer = $this->product('Outer');
        $this->addProductLine($outer, $inner, 2); // 2 per outer → 5

        $this->assertSame(5.0, $this->svc()->sellable($outer));
    }

    public function test_a_cyclic_recipe_returns_no_figure_instead_of_hanging(): void
    {
        $a = $this->product('A');
        $b = $this->product('B');
        $this->addProductLine($a, $b, 1);
        $this->addProductLine($b, $a, 1);

        $this->assertNull($this->svc()->sellable($a));
    }

    public function test_a_missing_sub_product_makes_the_combo_unsellable(): void
    {
        $combo = $this->product('Combo');
        $gone = $this->product('Gone', 10);
        $this->addProductLine($combo, $gone, 1);

        // Soft-delete: the relation no longer resolves, the line remains.
        $gone->delete();

        $this->assertSame(0.0, $this->svc()->sellable($combo->fresh()));
    }

    // ------------------------------------- products without any recipe

    public function test_a_product_without_a_recipe_reports_no_combo_figure(): void
    {
        $plain = $this->product('Plain', 12);

        $this->assertNull($this->svc()->sellable($plain));
        $this->assertSame(12.0, $this->svc()->effectiveAvailable($plain));
    }

    public function test_a_combo_ignores_its_own_stored_stock(): void
    {
        // The combo's own column is 2; the sub-products allow 10. Stock is
        // tracked by the sub-products, so 10 is the sellable figure.
        $belt = $this->product('Belt', 10);
        $combo = $this->product('Combo', 2);
        $this->addProductLine($combo, $belt, 1);

        $this->assertSame(10.0, $this->svc()->sellable($combo));
        // The stored balance is still reported separately.
        $this->assertSame(2.0, $combo->fresh()->available());
    }

    // --------------------------------------- read-only: no side effects

    public function test_computing_sellable_writes_nothing(): void
    {
        $belt = $this->product('Belt', 10);
        $bag = $this->product('Bag', 4);
        $combo = $this->product('Combo', 0);
        $this->addProductLine($combo, $belt, 1);
        $this->addProductLine($combo, $bag, 1);

        $ledgerBefore = ItemMovement::count();
        $snapshot = [
            'belt' => [$belt->fresh()->quantity_on_hand, $belt->fresh()->quantity_reserved],
            'bag' => [$bag->fresh()->quantity_on_hand, $bag->fresh()->quantity_reserved],
            'combo' => [$combo->fresh()->quantity_on_hand, $combo->fresh()->quantity_reserved],
        ];

        $this->svc()->sellable($combo);
        $this->svc()->effectiveAvailable($combo);

        $this->assertSame($ledgerBefore, ItemMovement::count());
        $this->assertSame($snapshot['belt'], [$belt->fresh()->quantity_on_hand, $belt->fresh()->quantity_reserved]);
        $this->assertSame($snapshot['bag'], [$bag->fresh()->quantity_on_hand, $bag->fresh()->quantity_reserved]);
        $this->assertSame($snapshot['combo'], [$combo->fresh()->quantity_on_hand, $combo->fresh()->quantity_reserved]);
    }

    /**
     * The existing deduction path must be untouched: selling a combo still
     * reserves its sub-products (and leaf items) exactly as before.
     */
    public function test_order_reservation_still_moves_stock_exactly_as_before(): void
    {
        $leather = $this->item('Leather', 10);
        $buckle = $this->item('Buckle', 10);

        $belt = $this->product('Belt', 10);
        $this->addItemLine($belt, $leather, 1);
        $this->addItemLine($belt, $buckle, 1);

        $combo = $this->product('Combo', 5);
        $this->addProductLine($combo, $belt, 1);

        [$data, $event] = $this->orderEvent($combo, 2);
        app(InventoryEngine::class)->processOrderEvent($data, $this->store, $event);

        // Sub-product and its leaf items, plus the combo's own stock.
        $this->assertSame(2.0, $belt->fresh()->quantity_reserved);
        $this->assertSame(2.0, $leather->fresh()->quantity_reserved);
        $this->assertSame(2.0, $buckle->fresh()->quantity_reserved);
        $this->assertSame(2.0, $combo->fresh()->quantity_reserved);

        // Derived figure afterwards: 10 belt stock − 2 reserved = 8.
        $this->assertSame(8.0, $this->svc()->sellable($combo->fresh()));
    }

    // ------------------------------------------------------- helpers

    private function orderEvent(Product $product, int $qty): array
    {
        $orderId = 9001;

        $event = WebhookEvent::create([
            'organization_id' => $this->org->id,
            'store_id' => $this->store->id,
            'woocommerce_order_id' => $orderId,
            'event_id' => 'evt_'.uniqid(),
            'nonce' => Str::random(32),
            'event_type' => 'order.sync',
            'payload' => json_encode(['order' => ['id' => $orderId]]),
            'status' => 'received',
        ]);

        $data = [
            'id' => $orderId,
            'number' => (string) $orderId,
            'status' => 'processing',
            // The engine reads line items from `items` and matches by SKU when
            // no Woo product id is supplied.
            'items' => [[
                'id' => 1,
                'product_id' => null,
                'name' => $product->name,
                'sku' => $product->sku,
                'quantity' => $qty,
            ]],
        ];

        return [$data, $event];
    }
}
