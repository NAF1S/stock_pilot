<?php

namespace Tests\Feature;

use App\Mail\MasterLoginCode;
use App\Models\Item;
use App\Models\MasterAdmin;
use App\Models\Organization;
use App\Models\Product;
use App\Models\StoreConnection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AdminMetricsTest extends TestCase
{
    use RefreshDatabase;

    private const MASTER_EMAIL = 'jubayernafim@gmail.com';

    protected function setUp(): void
    {
        parent::setUp();
        config(['stockpilot.master_email' => self::MASTER_EMAIL]);
    }

    public function test_overview_reports_exact_cross_tenant_totals(): void
    {
        // Alpha: 2 users, 3 stores, 5 items, 3 products.
        // Beta:  1 user,  1 store,  2 items, 2 products.
        $this->tenant('Alpha', 2, 3, 5, 3);
        $this->tenant('Beta', 1, 1, 2, 2);

        $this->loginAsMaster();

        $res = $this->getJson('/api/admin/overview');
        $res->assertStatus(200);

        $totals = $res->json('totals');

        $this->assertSame(2, $totals['organizations']);
        $this->assertSame(3, $totals['users']);
        $this->assertSame(4, $totals['stores']);
        $this->assertSame(7, $totals['items']);
        $this->assertSame(5, $totals['products']);
        $this->assertSame(2, $totals['by_status']['active']);
    }

    public function test_per_organization_usage_is_attributed_to_the_right_tenant(): void
    {
        [$orgA] = $this->tenant('Alpha', 2, 3, 5, 3);
        [$orgB] = $this->tenant('Beta', 1, 1, 2, 2);

        $this->loginAsMaster();

        $list = $this->getJson('/api/admin/organizations')->assertStatus(200);
        $rows = collect($list->json('data'))->keyBy('id');

        $this->assertSame(2, $rows[$orgA->id]['usage']['users']);
        $this->assertSame(3, $rows[$orgA->id]['usage']['stores']);
        $this->assertSame(5, $rows[$orgA->id]['usage']['items']);
        $this->assertSame(3, $rows[$orgA->id]['usage']['products']);

        $this->assertSame(1, $rows[$orgB->id]['usage']['users']);
        $this->assertSame(1, $rows[$orgB->id]['usage']['stores']);
        $this->assertSame(2, $rows[$orgB->id]['usage']['items']);
        $this->assertSame(2, $rows[$orgB->id]['usage']['products']);
    }

    public function test_status_filter_and_search_narrow_the_list(): void
    {
        $this->tenant('Alpha Shop', 1, 1, 1, 1);
        Organization::create(['name' => 'Zzz Pending', 'status' => Organization::STATUS_PENDING]);

        $this->loginAsMaster();

        $pending = $this->getJson('/api/admin/organizations?status=pending')->assertStatus(200);
        $this->assertSame(1, $pending->json('total'));
        $this->assertSame('Zzz Pending', $pending->json('data.0.name'));

        $search = $this->getJson('/api/admin/organizations?q=Alpha')->assertStatus(200);
        $this->assertSame(1, $search->json('total'));
        $this->assertSame('Alpha Shop', $search->json('data.0.name'));
    }

    public function test_detail_returns_team_and_shops(): void
    {
        [$org] = $this->tenant('Alpha', 2, 1, 1, 1);

        $this->loginAsMaster();

        $res = $this->getJson("/api/admin/organizations/{$org->id}")->assertStatus(200);

        $this->assertSame('Alpha', $res->json('organization.name'));
        $this->assertCount(2, $res->json('users'));
        $this->assertCount(1, $res->json('stores'));
        $this->assertSame(1, $res->json('organization.usage.stores'));
    }

    public function test_master_can_disable_a_single_member(): void
    {
        [$org, $users] = $this->tenant('Alpha', 2, 0, 0, 0);
        $target = $users->first();

        $this->loginAsMaster();

        $this->patchJson("/api/admin/organizations/{$org->id}/users/{$target->id}/active", [
            'is_active' => false,
        ])->assertStatus(200);

        $this->assertFalse($target->fresh()->is_active);
        $this->assertDatabaseHas('sp_master_activity', [
            'organization_id' => $org->id,
            'action' => 'user.deactivated',
        ]);
    }

    public function test_master_cannot_toggle_a_member_of_another_workspace(): void
    {
        [$orgA] = $this->tenant('Alpha', 1, 0, 0, 0);
        [, $usersB] = $this->tenant('Beta', 1, 0, 0, 0);

        $this->loginAsMaster();

        // Member B is addressed through workspace A's route.
        $this->patchJson("/api/admin/organizations/{$orgA->id}/users/{$usersB->first()->id}/active", [
            'is_active' => false,
        ])->assertStatus(404);
    }

    // --------------------------------------------------------------- helpers

    /**
     * @return array{0: Organization, 1: \Illuminate\Support\Collection<int, User>}
     */
    private function tenant(
        string $name,
        int $userCount,
        int $storeCount,
        int $itemCount,
        int $productCount,
    ): array {
        $org = Organization::create(['name' => $name, 'status' => Organization::STATUS_ACTIVE]);

        $users = collect(range(1, max(1, $userCount)))->take($userCount)->map(fn (int $i) => User::create([
            'organization_id' => $org->id,
            'name' => "{$name} User {$i}",
            'email' => strtolower($name)."{$i}@example.com",
            'password' => 'password123',
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]));

        for ($i = 0; $i < $storeCount; $i++) {
            StoreConnection::create([
                'organization_id' => $org->id,
                'name' => "{$name} Store {$i}",
                'store_url' => "https://store{$i}.test",
                'api_key' => "key_{$name}_{$i}",
                'api_secret' => 'secret_'.str_repeat('a', 40),
            ]);
        }

        for ($i = 0; $i < $itemCount; $i++) {
            Item::create([
                'organization_id' => $org->id,
                'name' => "{$name} Item {$i}",
                'sku' => "SKU-{$name}-{$i}",
                'unit' => 'pcs',
                'quantity_on_hand' => 10,
            ]);
        }

        for ($i = 0; $i < $productCount; $i++) {
            Product::create([
                'organization_id' => $org->id,
                'name' => "{$name} Product {$i}",
                'sku' => "PROD-{$name}-{$i}",
                'quantity_on_hand' => 5,
            ]);
        }

        return [$org, $users];
    }

    private function loginAsMaster(): void
    {
        Mail::fake();

        MasterAdmin::create([
            'name' => 'Master',
            'email' => self::MASTER_EMAIL,
            'password' => 'master-password-1',
            'is_active' => true,
        ]);

        $challengeId = $this->postJson('/api/admin/auth/login', [
            'email' => self::MASTER_EMAIL,
            'password' => 'master-password-1',
        ])->json('challenge_id');

        $code = null;
        Mail::assertSent(MasterLoginCode::class, function (MasterLoginCode $mail) use (&$code) {
            $code = $mail->code;

            return true;
        });

        $this->postJson('/api/admin/auth/verify', [
            'challenge_id' => $challengeId,
            'code' => $code,
        ])->assertStatus(200);
    }
}
