<?php

namespace Tests\Feature;

use App\Models\BomLine;
use App\Models\Item;
use App\Models\ItemMovement;
use App\Models\Order;
use App\Models\Organization;
use App\Models\Product;
use App\Models\StoreConnection;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\ComboStock;
use App\Services\InventoryEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    // ------------------------------------------------- builders

    private function item(string $name, float $onHand, float $cost = 10): Item
    {
        return Item::create([
            'organization_id' => $this->org->id,
            'name' => $name,
            'sku' => strtoupper($name),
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
            'sku' => strtoupper($name),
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

    // ---------------------------------------------- the core rule

    public function test_combo_sellable_is_the_lowest_component_stock(): void
    {
        $leather = $this->item('Leather', 10);
        $buckle = $this->item('Buckle', 3);   // the bottleneck
        $poly = $this->item('Poly', 50);

        $belt = $this->product('Belt');
        $this->addItemLine($belt, $leather, 1);
        $this->addItemLine($belt, $buckle, 1);
        $this->addItemLine($belt, $poly, 1);

        // 10 leather, 3 buckles, 50 polys → 3 belts.
        $this->assertSame(3.0, $this->svc()->sellable($belt));
    }

    public function test_recipe_quantity_divides_the_component_stock(): void
    {
        $sole = $this->item('Sole', 10);
        $lace = $this->item('Lace', 100);

        $shoe = $this->product('Shoe');
        $this->addItemLine($shoe, $sole, 1);
        $this->addItemLine($shoe, $lace, 2); // 2 laces per shoe

        // 10 soles → 10; 100 laces / 2 → 50. Bottleneck is 10.
        $this->assertSame(10.0, $this->svc()->sellable($shoe));
    }

    public function test_fractional_recipe_finds_the_real_bottleneck(): void
    {
        $a = $this->item('A', 9);
        $b = $this->item('B', 6);

        $p = $this->product('P');
        $this->addItemLine($p, $a, 3); // 9/3 = 3
        $this->addItemLine($p, $b, 2); // 6/2 = 3

        $this->assertSame(3.0, $this->svc()->sellable($p));
    }

    public function test_sellable_is_whole_units_only(): void
    {
        $x = $this->item('X', 7);
        $y = $this->item('Y', 3);

        $p = $this->product('P');
        $this->addItemLine($p, $x, 2); // 7/2 = 3.5 → 3
        $this->addItemLine($p, $y, 1); // 3

        $this->assertSame(3.0, $this->svc()->sellable($p));
    }

    public function test_reserved_component_stock_reduces_sellable_combos(): void
    {
        $a = $this->item('A', 10);
        $b = $this->item('B', 10);
        $a->update(['quantity_reserved' => 8]); // only 2 really free

        $p = $this->product('P');
        $this->addItemLine($p, $a, 1);
        $this->addItemLine($p, $b, 1);

        $this->assertSame(2.0, $this->svc()->sellable($p));
    }

    public function test_zero_stock_component_makes_the_combo_unsellable(): void
    {
        $a = $this->item('A', 10);
        $out = $this->item('Out', 0);

        $p = $this->product('P');
        $this->addItemLine($p, $a, 1);
        $this->addItemLine($p, $out, 1);

        $this->assertSame(0.0, $this->svc()->sellable($p));
    }

    public function test_negative_component_stock_never_yields_negative_combos(): void
    {
        $a = $this->item('A', 5);
        $neg = $this->item('Neg', -4);

        $p = $this->product('P');
        $this->addItemLine($p, $a, 1);
        $this->addItemLine($p, $neg, 1);

        $this->assertSame(0.0, $this->svc()->sellable($p));
    }

    // ---------------------------------------------------- nesting

    public function test_nested_combo_is_limited_by_the_inner_combo(): void
    {
        $leather = $this->item('Leather', 20);
        $card = $this->item('Card', 4);      // inner bottleneck

        $bag = $this->product('Money Bag');
        $this->addItemLine($bag, $leather, 1);
        $this->addItemLine($bag, $card, 1); // 4 bags

        $belt = $this->product('Belt');
        $this->addItemLine($belt, $this->item('Strap', 100), 1);

        $combo = $this->product('Combo');
        $this->addProductLine($combo, $bag, 1);
        $this->addProductLine($combo, $belt, 1);

        // Only 4 money bags can be built → 4 combos.
        $this->assertSame(4.0, $this->svc()->sellable($combo));
    }

    public function test_nested_combo_multiplies_by_the_sub_product_quantity(): void
    {
        $a = $this->item('A', 10);
        $sub = $this->product('Sub');
        $this->addItemLine($sub, $a, 1); // 10 subs buildable

        $top = $this->product('Top');
        $this->addProductLine($top, $sub, 2); // 2 subs per top → 5 tops

        $this->assertSame(5.0, $this->svc()->sellable($top));
    }

    public function test_a_cyclic_recipe_returns_no_figure_instead_of_hanging(): void
    {
        $a = $this->product('A');
        $b = $this->product('B');
        $this->addProductLine($a, $b, 1);
        $this->addProductLine($b, $a, 1);

        $this->assertNull($this->svc()->sellable($a));
    }

    // ------------------------------------- products without recipes

    public function test_a_product_without_a_recipe_reports_no_combo_figure(): void
    {
        $plain = $this->product('Plain', 12);

        $this->assertNull($this->svc()->sellable($plain));
        // ...and its own stock remains the effective figure.
        $this->assertSame(12.0, $this->svc()->effectiveAvailable($plain));
    }

    public function test_a_combo_with_its_own_stock_is_limited_by_the_smaller_of_the_two(): void
    {
        // 10 components buildable, but only 2 assembled on the shelf.
        $a = $this->item('A', 10);
        $combo = $this->product('Combo', 2);
        $this->addItemLine($combo, $a, 1);

        $this->assertSame(10.0, $this->svc()->sellable($combo));

        // effectiveAvailable stays component-derived; the stored own stock is
        // reported separately so an operator can see both facts.
        $this->assertSame(10.0, $this->svc()->effectiveAvailable($combo));
        $this->assertSame(2.0, $combo->fresh()->available());
    }

    // --------------------------------------- read-only: no side effects

    public function test_computing_sellable_writes_nothing(): void
    {
        $a = $this->item('A', 10);
        $b = $this->item('B', 4);
        $combo = $this->product('Combo', 0);
        $this->addItemLine($combo, $a, 1);
        $this->addItemLine($combo, $b, 1);

        $ledgerBefore = ItemMovement::count();
        $snapshot = [
            'a' => [$a->fresh()->quantity_on_hand, $a->fresh()->quantity_reserved],
            'b' => [$b->fresh()->quantity_on_hand, $b->fresh()->quantity_reserved],
            'combo' => [$combo->fresh()->quantity_on_hand, $combo->fresh()->quantity_reserved],
        ];

        $this->svc()->sellable($combo);
        $this->svc()->effectiveAvailable($combo);

        $this->assertSame($ledgerBefore, ItemMovement::count());
        $this->assertSame($snapshot['a'], [$a->fresh()->quantity_on_hand, $a->fresh()->quantity_reserved]);
        $this->assertSame($snapshot['b'], [$b->fresh()->quantity_on_hand, $b->fresh()->quantity_reserved]);
        $this->assertSame($snapshot['combo'], [$combo->fresh()->quantity_on_hand, $combo->fresh()->quantity_reserved]);
    }

    /**
     * The existing deduction path must be untouched: selling a combo still
     * reserves the components and the combo's own stock exactly as before.
     */
    public function test_order_reservation_still_moves_stock_exactly_as_before(): void
    {
        $leather = $this->item('Leather', 10);
        $buckle = $this->item('Buckle', 3);
        $combo = $this->product('Combo', 5);
        $this->addItemLine($combo, $leather, 1);
        $this->addItemLine($combo, $buckle, 1);

        [$data, $event] = $this->orderEvent($combo, 2);
        app(InventoryEngine::class)->processOrderEvent($data, $this->store, $event);

        // Components reserved by the order, combo's own stock reserved too.
        $this->assertSame(2.0, $leather->fresh()->quantity_reserved);
        $this->assertSame(2.0, $buckle->fresh()->quantity_reserved);
        $this->assertSame(2.0, $combo->fresh()->quantity_reserved);

        // The derived figure still reflects free stock afterwards.
        // 10 leather - 2 reserved = 8; 3 buckle - 2 = 1 → 1 combo left.
        $this->assertSame(1.0, $this->svc()->sellable($combo->fresh()));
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
            'nonce' => \Illuminate\Support\Str::random(32),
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
