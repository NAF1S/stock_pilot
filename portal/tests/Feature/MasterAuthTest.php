<?php

namespace Tests\Feature;

use App\Mail\MasterLoginCode;
use App\Models\MasterAdmin;
use App\Models\MasterLoginChallenge;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class MasterAuthTest extends TestCase
{
    use RefreshDatabase;

    private const MASTER_EMAIL = 'jubayernafim@gmail.com';

    private const MASTER_PASSWORD = 'super-secret-password';

    private MasterAdmin $master;

    protected function setUp(): void
    {
        parent::setUp();

        config(['stockpilot.master_email' => self::MASTER_EMAIL]);

        $this->master = MasterAdmin::create([
            'name' => 'Master',
            'email' => self::MASTER_EMAIL,
            'password' => self::MASTER_PASSWORD,
            'is_active' => true,
        ]);
    }

    // ------------------------------------------------------- step 1: password

    public function test_password_step_emails_a_code_and_does_not_authenticate(): void
    {
        Mail::fake();

        $res = $this->postJson('/api/admin/auth/login', [
            'email' => self::MASTER_EMAIL,
            'password' => self::MASTER_PASSWORD,
        ]);

        $res->assertStatus(200);
        $res->assertJsonStructure(['challenge_id', 'expires_in', 'email_masked']);

        Mail::assertSent(MasterLoginCode::class, self::MASTER_EMAIL);

        // The password step alone must never mint a session.
        $this->assertGuest('master');
        $this->assertDatabaseCount('sp_master_login_challenges', 1);
    }

    public function test_wrong_password_is_rejected(): void
    {
        Mail::fake();

        $this->postJson('/api/admin/auth/login', [
            'email' => self::MASTER_EMAIL,
            'password' => 'wrong-password',
        ])->assertStatus(422);

        Mail::assertNothingSent();
        $this->assertDatabaseCount('sp_master_login_challenges', 0);
    }

    public function test_an_address_other_than_the_configured_master_email_cannot_log_in(): void
    {
        Mail::fake();

        // A real row with the right password, but not the configured address.
        MasterAdmin::create([
            'name' => 'Imposter',
            'email' => 'imposter@example.com',
            'password' => 'another-password',
            'is_active' => true,
        ]);

        $this->postJson('/api/admin/auth/login', [
            'email' => 'imposter@example.com',
            'password' => 'another-password',
        ])->assertStatus(422);

        Mail::assertNothingSent();
    }

    public function test_inactive_master_cannot_start_a_login(): void
    {
        Mail::fake();

        $this->master->update(['is_active' => false]);

        $this->postJson('/api/admin/auth/login', [
            'email' => self::MASTER_EMAIL,
            'password' => self::MASTER_PASSWORD,
        ])->assertStatus(422);

        Mail::assertNothingSent();
    }

    // ----------------------------------------------------------- step 2: OTP

    public function test_correct_code_authenticates_the_master_guard_only(): void
    {
        $challengeId = $this->startChallenge();
        $code = $this->codeFor($challengeId);

        $res = $this->postJson('/api/admin/auth/verify', [
            'challenge_id' => $challengeId,
            'code' => $code,
        ]);

        $res->assertStatus(200);
        $res->assertJsonPath('master.email', self::MASTER_EMAIL);

        $this->assertAuthenticatedAs($this->master, 'master');
        $this->assertGuest('web');

        $this->assertDatabaseHas('sp_master_login_challenges', [
            'id' => $challengeId,
        ]);
        $this->assertNotNull(MasterLoginChallenge::find($challengeId)->consumed_at);
        $this->assertDatabaseHas('sp_master_activity', ['action' => 'master.login']);
    }

    public function test_wrong_code_counts_an_attempt_and_does_not_authenticate(): void
    {
        $challengeId = $this->startChallenge();

        $res = $this->postJson('/api/admin/auth/verify', [
            'challenge_id' => $challengeId,
            'code' => '000000',
        ]);

        $res->assertStatus(422);
        $this->assertGuest('master');
        $this->assertSame(1, MasterLoginChallenge::find($challengeId)->attempts);
    }

    public function test_challenge_dies_after_five_failed_attempts(): void
    {
        $challengeId = $this->startChallenge();

        for ($i = 0; $i < MasterLoginChallenge::MAX_ATTEMPTS; $i++) {
            $this->postJson('/api/admin/auth/verify', [
                'challenge_id' => $challengeId,
                'code' => '000000',
            ])->assertStatus(422);
        }

        // The right code no longer helps.
        $this->postJson('/api/admin/auth/verify', [
            'challenge_id' => $challengeId,
            'code' => $this->codeFor($challengeId),
        ])->assertStatus(422);

        $this->assertGuest('master');
    }

    public function test_expired_challenge_is_rejected(): void
    {
        $challengeId = $this->startChallenge();
        $code = $this->codeFor($challengeId);

        MasterLoginChallenge::whereKey($challengeId)->update(['expires_at' => now()->subMinute()]);

        $this->postJson('/api/admin/auth/verify', [
            'challenge_id' => $challengeId,
            'code' => $code,
        ])->assertStatus(422);

        $this->assertGuest('master');
    }

    public function test_a_code_cannot_be_used_twice(): void
    {
        $challengeId = $this->startChallenge();
        $code = $this->codeFor($challengeId);

        $this->postJson('/api/admin/auth/verify', ['challenge_id' => $challengeId, 'code' => $code])
            ->assertStatus(200);

        $this->postJson('/api/admin/auth/verify', ['challenge_id' => $challengeId, 'code' => $code])
            ->assertStatus(422);
    }

    // ------------------------------------------------------------ guard edges

    public function test_admin_api_requires_a_session(): void
    {
        $this->getJson('/api/admin/overview')->assertStatus(401);
    }

    public function test_a_password_only_session_without_the_code_flag_is_rejected(): void
    {
        // Simulate a half-finished login: guard set, but no 2FA stamp.
        $this->actingAs($this->master, 'master');

        $res = $this->getJson('/api/admin/overview');

        $res->assertStatus(401);
        $res->assertJsonPath('code', 'master_2fa_required');
    }

    public function test_a_tenant_admin_cannot_reach_the_master_api(): void
    {
        $org = Organization::create(['name' => 'Tenant Org']);
        $tenantAdmin = User::create([
            'organization_id' => $org->id,
            'name' => 'Tenant Admin',
            'email' => 'tenant@example.com',
            'password' => 'password123',
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($tenantAdmin);

        $this->getJson('/api/admin/overview')->assertStatus(401);
    }

    public function test_master_session_cannot_read_the_tenant_api(): void
    {
        $this->loginAsMaster();

        $this->getJson('/api/dashboard')->assertStatus(401);
    }

    // --------------------------------------------------------------- helpers

    private function startChallenge(): int
    {
        Mail::fake();

        return $this->postJson('/api/admin/auth/login', [
            'email' => self::MASTER_EMAIL,
            'password' => self::MASTER_PASSWORD,
        ])->json('challenge_id');
    }

    /**
     * The plaintext code is only ever in the email, so tests intercept the
     * mailable rather than reading it back out of the database.
     */
    private function codeFor(int $challengeId): string
    {
        $code = null;

        Mail::assertSent(MasterLoginCode::class, function (MasterLoginCode $mail) use (&$code) {
            $code = $mail->code;

            return true;
        });

        return $code;
    }

    private function loginAsMaster(): void
    {
        $challengeId = $this->startChallenge();
        $code = $this->codeFor($challengeId);

        $this->postJson('/api/admin/auth/verify', ['challenge_id' => $challengeId, 'code' => $code])
            ->assertStatus(200);
    }
}
