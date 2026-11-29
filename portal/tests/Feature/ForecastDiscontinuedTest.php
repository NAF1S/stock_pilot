<?php

namespace Tests\Feature;

use App\Models\DemandForecast;
use App\Models\Item;
use App\Models\Organization;
use App\Models\Product;
use App\Models\RestockRecommendation;
use App\Models\StockoutRisk;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ForecastDiscontinuedTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::create(['name' => 'Forecast Org']);
        $this->manager = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Manager',
            'email' => 'forecast-manager@example.com',
            'password' => 'secret1234',
            'role' => 'manager',
            'is_active' => true,
        ]);
    }

    public function test_marking_item_and_product_discontinued_excludes_them_from_forecasts(): void
    {
        Sanctum::actingAs($this->manager);

        $item = Item::create([
            'organization_id' => $this->org->id,
            'name' => 'Old Leather Strap',
            'sku' => 'OLS-1',
            'unit' => 'pcs',
            'cost_price' => 10,
            'quantity_on_hand' => 5,
            'quantity_reserved' => 0,
            'low_stock_threshold' => 2,
        ]);

        $product = Product::create([
            'organization_id' => $this->org->id,
            'name' => 'Legacy Wallet',
            'sku' => 'LW-1',
            'source' => 'manual',
            'price' => 50,
            'quantity_on_hand' => 3,
            'quantity_reserved' => 0,
            'low_stock_threshold' => 1,
        ]);

        foreach ([['item', $item->id], ['product', $product->id]] as [$type, $id]) {
            StockoutRisk::create([
                'organization_id' => $this->org->id,
                'entity_type' => $type,
                'entity_id' => $id,
                'current_stock' => 3,
                'daily_burn_rate' => 1,
                'days_until_stockout' => 3,
                'risk_level' => 'critical',
                'model_version' => 'prophet-v2',
                'calculated_at' => now(),
            ]);

            RestockRecommendation::create([
                'organization_id' => $this->org->id,
                'entity_type' => $type,
                'entity_id' => $id,
                'recommended_reorder_qty' => 30,
                'urgency' => 'high',
                'status' => 'pending',
                'model_version' => 'prophet-v2',
            ]);

            DemandForecast::create([
                'organization_id' => $this->org->id,
                'entity_type' => $type,
                'entity_id' => $id,
                'forecast_date' => now()->addDay()->toDateString(),
                'predicted_quantity' => 2,
                'lower_bound' => 1,
                'upper_bound' => 3,
                'model_version' => 'prophet-v2',
            ]);
        }

        // Discontinue item via /forecasts/discontinued
        $this->postJson('/api/forecasts/discontinued', [
            'entity_type' => 'item',
            'entity_id' => $item->id,
            'is_discontinued' => true,
        ])->assertOk()->assertJsonPath('is_discontinued', true);

        // Discontinue product via PUT /products/{id}
        $this->putJson("/api/products/{$product->id}", [
            'is_discontinued' => true,
        ])->assertOk()->assertJsonPath('product.is_discontinued', true);

        $this->getJson('/api/forecasts/summary')
            ->assertOk()
            ->assertJsonPath('counts.critical', 0)
            ->assertJsonPath('counts.urgent_recommendations', 0);

        $this->getJson('/api/forecasts/risks')->assertOk()->assertJsonCount(0, 'risks');
        $this->getJson('/api/forecasts/index')->assertOk()->assertJsonCount(0, 'entities');
        $this->getJson('/api/forecasts/discontinued')->assertOk()->assertJsonCount(2, 'entities');

        // Re-enable product
        $this->postJson('/api/forecasts/discontinued', [
            'entity_type' => 'product',
            'entity_id' => $product->id,
            'is_discontinued' => false,
        ])->assertOk()->assertJsonPath('is_discontinued', false);

        $this->getJson('/api/forecasts/discontinued')->assertOk()->assertJsonCount(1, 'entities');
    }
}
