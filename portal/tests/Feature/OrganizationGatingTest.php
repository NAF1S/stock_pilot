<?php

namespace Tests\Feature;

use App\Mail\MasterLoginCode;
use App\Models\MasterAdmin;
use App\Models\Organization;
use App\Models\StoreConnection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class OrganizationGatingTest extends TestCase
{
    use RefreshDatabase;

    private const MASTER_EMAIL = 'jubayernafim@gmail.com';

    private const MASTER_PASSWORD = 'master-password-1';

    protected function setUp(): void
    {
        parent::setUp();
        config(['stockpilot.master_email' => self::MASTER_EMAIL]);

        MasterAdmin::create([
            'name' => 'Master',
            'email' => self::MASTER_EMAIL,
            'password' => self::MASTER_PASSWORD,
            'is_active' => true,
        ]);
    }

    // --------------------------------------------------------- registration

    public function test_registration_creates_a_pending_workspace_and_does_not_sign_in(): void
    {
        $res = $this->postJson('/api/auth/register', [
            'name' => 'Alice Merchant',
            'email' => 'alice@store-alpha.com',
            'password' => 'secret1234',
            'organization_name' => 'Store Alpha',
            'currency' => 'USD',
        ]);

        $res->assertStatus(201);
        $res->assertJsonPath('pending_approval', true);
        $res->assertJsonPath('user.organization.status', 'pending');

        $this->assertGuest();
        $this->assertDatabaseHas('sp_organizations', [
            'name' => 'Store Alpha',
            'status' => Organization::STATUS_PENDING,
        ]);
    }

    // ------------------------------------------------------------ the gate

    public function test_pending_workspace_is_blocked_from_the_product(): void
    {
        [, $user] = $this->pendingTenant();

        $res = $this->actingAs($user)->getJson('/api/dashboard');

        $res->assertStatus(403);
        $res->assertJsonPath('code', 'org_pending');

        $this->actingAs($user)->postJson('/api/items', [
            'name' => 'Blocked Item',
            'sku' => 'BLOCK-1',
            'unit' => 'pcs',
        ])->assertStatus(403);
    }

    public function test_a_blocked_tenant_can_still_read_its_own_status_and_sign_out(): void
    {
        [, $user] = $this->pendingTenant();

        $me = $this->actingAs($user)->getJson('/api/auth/me');
        $me->assertStatus(200);
        $me->assertJsonPath('user.organization.status', 'pending');

        $this->actingAs($user)->postJson('/api/auth/logout')->assertStatus(200);
    }

    public function test_pending_tenant_cannot_log_in(): void
    {
        [, $user] = $this->pendingTenant();

        $res = $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'password123',
        ]);

        $res->assertStatus(403);
        $res->assertJsonPath('code', 'org_pending');
        $this->assertGuest();
    }

    public function test_approving_a_workspace_lets_the_tenant_back_in(): void
    {
        [$org, $user] = $this->pendingTenant();

        // Blocked at the login door while pending.
        $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'password123',
        ])->assertStatus(403)->assertJsonPath('code', 'org_pending');

        $this->masterSession()
            ->patchJson("/api/admin/organizations/{$org->id}/status", ['status' => 'active'])
            ->assertStatus(200);

        // ...and admitted once approved.
        $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'password123',
        ])->assertStatus(200);

        $this->getJson('/api/dashboard')->assertStatus(200);
    }

    // ------------------------------------------------------- held/cancelled

    public function test_holding_a_workspace_kills_its_sessions_immediately(): void
    {
        [$org, $user] = $this->activeTenant();

        DB::table('sessions')->insert([
            'id' => Str::random(40),
            'user_id' => $user->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'phpunit',
            'payload' => '',
            'last_activity' => time(),
        ]);
        $this->assertSame(1, DB::table('sessions')->where('user_id', $user->id)->count());

        $this->masterSession()
            ->patchJson("/api/admin/organizations/{$org->id}/status", [
                'status' => 'on_hold',
                'reason' => 'November invoice unpaid',
            ])->assertStatus(200);

        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
        $this->assertSame('November invoice unpaid', $org->fresh()->status_reason);

        $res = $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'password123',
        ]);
        $res->assertStatus(403);
        $res->assertJsonPath('code', 'org_on_hold');
    }

    public function test_holding_requires_a_reason(): void
    {
        [$org] = $this->activeTenant();

        $this->masterSession()
            ->patchJson("/api/admin/organizations/{$org->id}/status", ['status' => 'on_hold'])
            ->assertStatus(422);
    }

    public function test_illegal_transition_is_rejected(): void
    {
        [$org] = $this->activeTenant();

        // active -> pending is not a legitimate move.
        $this->masterSession()
            ->patchJson("/api/admin/organizations/{$org->id}/status", ['status' => 'pending'])
            ->assertStatus(422);
    }

    public function test_reactivating_a_cancelled_workspace_restores_access(): void
    {
        [$org, $user] = $this->activeTenant();

        $master = $this->masterSession();
        $master->patchJson("/api/admin/organizations/{$org->id}/status", [
            'status' => 'cancelled',
            'reason' => 'customer cancelled',
        ])->assertStatus(200);

        $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'password123',
        ])->assertStatus(403)->assertJsonPath('code', 'org_cancelled');

        $master->patchJson("/api/admin/organizations/{$org->id}/status", ['status' => 'active'])
            ->assertStatus(200);

        $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'password123',
        ])->assertStatus(200);

        $this->assertNull($org->fresh()->cancelled_at);
        $this->getJson('/api/dashboard')->assertStatus(200);
    }

    // -------------------------------------------------------------- webhooks

    public function test_webhooks_from_a_held_workspace_are_refused(): void
    {
        [$org] = $this->activeTenant();

        $secret = 'secret_alpha_123456789012345678901234567890';
        StoreConnection::create([
            'organization_id' => $org->id,
            'name' => 'Store',
            'store_url' => 'https://store.test',
            'api_key' => 'sp_key_held',
            'api_secret' => $secret,
        ]);

        $this->masterSession()
            ->patchJson("/api/admin/organizations/{$org->id}/status", [
                'status' => 'on_hold',
                'reason' => 'unpaid',
            ])->assertStatus(200);

        $this->signedWebhook('sp_key_held', $secret)->assertStatus(403);
    }

    // --------------------------------------------------------------- helpers

    /** @return array{0: Organization, 1: User} */
    private function pendingTenant(): array
    {
        return $this->tenantWithStatus(Organization::STATUS_PENDING, 'Pending Co', 'owner@pending.test');
    }

    /** @return array{0: Organization, 1: User} */
    private function activeTenant(): array
    {
        return $this->tenantWithStatus(Organization::STATUS_ACTIVE, 'Active Co', 'owner@active.test');
    }

    /** @return array{0: Organization, 1: User} */
    private function tenantWithStatus(string $status, string $name, string $email): array
    {
        $org = Organization::create(['name' => $name, 'status' => $status]);

        $user = User::create([
            'organization_id' => $org->id,
            'name' => 'Owner',
            'email' => $email,
            'password' => 'password123',
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        return [$org, $user];
    }

    /**
     * Log the master in on this test's session. Used only by tests that do not
     * also need a live tenant session — `actingAs()` shares one session, so a
     * test that needs both must assert the tenant side by its DB effect or a
     * fresh login instead.
     */
    private function masterSession(): self
    {
        Mail::fake();

        $challengeId = $this->postJson('/api/admin/auth/login', [
            'email' => self::MASTER_EMAIL,
            'password' => self::MASTER_PASSWORD,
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

        return $this;
    }

    private function signedWebhook(string $apiKey, string $secret)
    {
        $timestamp = (string) time();
        $nonce = 'nonce_'.Str::random(16);
        $eventId = 'evt_'.Str::random(16);
        $body = json_encode(['order' => ['id' => 4242, 'number' => '4242', 'status' => 'pending', 'line_items' => []]]);

        $sig = base64_encode(hash_hmac('sha256', "{$timestamp}:{$nonce}:{$eventId}:{$body}", $secret, true));

        return $this->call(
            'POST',
            '/api/webhooks/orders',
            [],
            [],
            [],
            [
                'HTTP_X_API_KEY' => $apiKey,
                'HTTP_X_TIMESTAMP' => $timestamp,
                'HTTP_X_NONCE' => $nonce,
                'HTTP_X_EVENT_ID' => $eventId,
                'HTTP_X_SIGNATURE' => $sig,
                'CONTENT_TYPE' => 'application/json',
            ],
            $body,
        );
    }
}
