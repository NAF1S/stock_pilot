<?php

namespace Tests\Feature;

use App\Mail\MasterPasswordChanged;
use App\Mail\MasterPasswordResetCode;
use App\Models\MasterAdmin;
use App\Models\MasterLoginChallenge;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class MasterPasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private const MASTER_EMAIL = 'jubayernafim@gmail.com';

    private const OLD_PASSWORD = 'old-master-password';

    private const NEW_PASSWORD = 'Brand-New-Master-Pass9!';

    private MasterAdmin $master;

    protected function setUp(): void
    {
        parent::setUp();
        config(['stockpilot.master_email' => self::MASTER_EMAIL]);

        $this->master = MasterAdmin::create([
            'name' => 'Master',
            'email' => self::MASTER_EMAIL,
            'password' => self::OLD_PASSWORD,
            'is_active' => true,
        ]);
    }

    // ------------------------------------------------------------- forgot

    public function test_forgot_emails_a_reset_code_to_the_master(): void
    {
        Mail::fake();

        $this->postJson('/api/admin/auth/forgot', ['email' => self::MASTER_EMAIL])
            ->assertStatus(200)
            ->assertJsonPath('ok', true);

        Mail::assertSent(MasterPasswordResetCode::class, self::MASTER_EMAIL);

        $this->assertDatabaseHas('sp_master_login_challenges', [
            'master_admin_id' => $this->master->id,
            'purpose' => MasterLoginChallenge::PURPOSE_RESET,
        ]);
    }

    public function test_forgot_never_reveals_whether_the_address_is_the_master(): void
    {
        Mail::fake();

        $real = $this->postJson('/api/admin/auth/forgot', ['email' => self::MASTER_EMAIL]);
        $fake = $this->postJson('/api/admin/auth/forgot', ['email' => 'someone-else@example.com']);

        // Identical body and status: no account enumeration.
        $real->assertStatus(200);
        $fake->assertStatus(200);
        $this->assertSame($real->json(), $fake->json());

        Mail::assertSent(MasterPasswordResetCode::class, 1);
    }

    public function test_forgot_does_not_return_a_challenge_id(): void
    {
        Mail::fake();

        $res = $this->postJson('/api/admin/auth/forgot', ['email' => self::MASTER_EMAIL]);

        $this->assertArrayNotHasKey('challenge_id', $res->json());
    }

    // -------------------------------------------------------------- reset

    public function test_correct_code_sets_the_new_password_and_revokes_sessions(): void
    {
        Mail::fake();
        $code = $this->requestCode();

        $this->postJson('/api/admin/auth/reset', [
            'email' => self::MASTER_EMAIL,
            'code' => $code,
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ])->assertStatus(200)->assertJsonPath('ok', true);

        // The stored hash now matches the new password, not the old one.
        $fresh = $this->master->fresh();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $fresh->password));
        $this->assertFalse(Hash::check(self::OLD_PASSWORD, $fresh->password));

        Mail::assertSent(MasterPasswordChanged::class, self::MASTER_EMAIL);
    }

    public function test_the_new_password_actually_authenticates_on_login(): void
    {
        Mail::fake();
        $this->resetWith($this->requestCode(), self::NEW_PASSWORD);

        Mail::fake();
        $this->postJson('/api/admin/auth/login', [
            'email' => self::MASTER_EMAIL,
            'password' => self::NEW_PASSWORD,
        ])->assertStatus(200);
    }

    public function test_the_old_password_no_longer_works(): void
    {
        Mail::fake();
        $this->resetWith($this->requestCode(), self::NEW_PASSWORD);

        Mail::fake();
        $this->postJson('/api/admin/auth/login', [
            'email' => self::MASTER_EMAIL,
            'password' => self::OLD_PASSWORD,
        ])->assertStatus(422);
    }

    public function test_a_reset_code_can_only_be_used_once(): void
    {
        Mail::fake();
        $code = $this->requestCode();

        $this->resetWith($code, self::NEW_PASSWORD)->assertStatus(200);

        // Same code again: the challenge is burned.
        $this->postJson('/api/admin/auth/reset', [
            'email' => self::MASTER_EMAIL,
            'code' => $code,
            'password' => 'Another-Password-123!',
            'password_confirmation' => 'Another-Password-123!',
        ])->assertStatus(422);

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $this->master->fresh()->password));
    }

    public function test_wrong_code_does_not_reset_the_password(): void
    {
        Mail::fake();
        $this->requestCode();

        $this->postJson('/api/admin/auth/reset', [
            'email' => self::MASTER_EMAIL,
            'code' => '000000',
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ])->assertStatus(422);

        $this->assertTrue(Hash::check(self::OLD_PASSWORD, $this->master->fresh()->password));
    }

    public function test_code_dies_after_max_attempts(): void
    {
        Mail::fake();
        $code = $this->requestCode();

        // Burn the budget down to the last attempt without tripping the route
        // throttle (6/min), then spend the final attempt over HTTP.
        MasterLoginChallenge::where('purpose', MasterLoginChallenge::PURPOSE_RESET)
            ->update(['attempts' => MasterLoginChallenge::MAX_ATTEMPTS - 1]);

        $this->postJson('/api/admin/auth/reset', [
            'email' => self::MASTER_EMAIL,
            'code' => '000000',
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ])->assertStatus(422);

        $this->assertSame(
            MasterLoginChallenge::MAX_ATTEMPTS,
            MasterLoginChallenge::where('purpose', MasterLoginChallenge::PURPOSE_RESET)->first()->attempts,
        );

        // The real code is now worthless.
        $this->resetWith($code, self::NEW_PASSWORD)->assertStatus(422);
        $this->assertTrue(Hash::check(self::OLD_PASSWORD, $this->master->fresh()->password));
    }

    public function test_expired_code_is_rejected(): void
    {
        Mail::fake();
        $code = $this->requestCode();

        MasterLoginChallenge::where('purpose', MasterLoginChallenge::PURPOSE_RESET)
            ->update(['expires_at' => now()->subMinute()]);

        $this->resetWith($code, self::NEW_PASSWORD)->assertStatus(422);
        $this->assertTrue(Hash::check(self::OLD_PASSWORD, $this->master->fresh()->password));
    }

    public function test_a_login_code_cannot_be_spent_on_a_password_reset(): void
    {
        Mail::fake();

        // A sign-in challenge with a known code.
        $login = app(\App\Services\Admin\MasterChallengeService::class)->issue(
            $this->master,
            MasterLoginChallenge::PURPOSE_LOGIN,
            request(),
        );
        $loginCode = $login['code'];

        $this->postJson('/api/admin/auth/reset', [
            'email' => self::MASTER_EMAIL,
            'code' => $loginCode,
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ])->assertStatus(422);

        $this->assertTrue(Hash::check(self::OLD_PASSWORD, $this->master->fresh()->password));
    }

    public function test_weak_passwords_are_rejected(): void
    {
        Mail::fake();
        $code = $this->requestCode();

        foreach (['short1!A', 'alllowercase123!', 'NoNumbershere!', 'NoSymbols12345'] as $weak) {
            $this->postJson('/api/admin/auth/reset', [
                'email' => self::MASTER_EMAIL,
                'code' => $code,
                'password' => $weak,
                'password_confirmation' => $weak,
            ])->assertStatus(422);
        }

        $this->assertTrue(Hash::check(self::OLD_PASSWORD, $this->master->fresh()->password));
    }

    public function test_mismatched_confirmation_is_rejected(): void
    {
        Mail::fake();
        $code = $this->requestCode();

        $this->postJson('/api/admin/auth/reset', [
            'email' => self::MASTER_EMAIL,
            'code' => $code,
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => 'Something-Else-99!',
        ])->assertStatus(422);
    }

    // ------------------------------------------- session revocation (core)

    public function test_reset_revokes_master_sessions_but_leaves_tenant_sessions(): void
    {
        Mail::fake();

        // Exercise the database driver path explicitly; the test harness
        // defaults to the array driver, where rows cannot be enumerated.
        config(['session.driver' => 'database']);

        $masterKey = 'login_master_'.sha1(\Illuminate\Auth\SessionGuard::class);
        $tenantKey = 'login_web_'.sha1(\Illuminate\Auth\SessionGuard::class);

        DB::table('sessions')->insert([
            ['id' => Str::random(40), 'user_id' => null, 'ip_address' => '127.0.0.1', 'user_agent' => 't',
                'payload' => json_encode([$masterKey => 1]), 'last_activity' => time()],
            ['id' => Str::random(40), 'user_id' => 5, 'ip_address' => '127.0.0.1', 'user_agent' => 't',
                'payload' => json_encode([$tenantKey => 5]), 'last_activity' => time()],
        ]);

        $this->assertSame(2, DB::table('sessions')->count());

        $this->resetWith($this->requestCode(), self::NEW_PASSWORD)->assertStatus(200);

        // The master row is gone and the tenant row survives. Asserted by
        // content, not by count: switching to the database driver also writes
        // the test request's own session row.
        $remaining = DB::table('sessions')->pluck('payload');

        $this->assertFalse(
            $remaining->contains(fn ($p) => str_contains((string) $p, $masterKey)),
            'A master session row survived the password reset.',
        );
        $this->assertTrue(
            $remaining->contains(fn ($p) => str_contains((string) $p, $tenantKey)),
            'The password reset wrongly destroyed a tenant session.',
        );
    }

    /**
     * The driver-independent half: a session established before the reset is
     * refused even if its session row still exists (file/redis/cookie drivers
     * cannot be enumerated, so this is the guarantee that actually covers them).
     */
    public function test_a_session_established_before_the_reset_is_rejected(): void
    {
        Mail::fake();
        $this->resetWith($this->requestCode(), self::NEW_PASSWORD)->assertStatus(200);

        // Simulate a still-signed-in master whose 2FA stamp predates the change.
        $this->actingAs($this->master->fresh(), 'master');
        $this->withSession([
            'master_2fa_at' => now()->subHour()->getTimestamp(),
        ]);

        $res = $this->getJson('/api/admin/overview');

        $res->assertStatus(401);
        $res->assertJsonPath('code', 'master_2fa_required');
    }

    public function test_a_fresh_session_after_the_reset_is_accepted(): void
    {
        Mail::fake();
        $this->resetWith($this->requestCode(), self::NEW_PASSWORD)->assertStatus(200);

        $this->actingAs($this->master->fresh(), 'master');
        $this->withSession([
            'master_2fa_at' => now()->addMinute()->getTimestamp(),
        ]);

        $this->getJson('/api/admin/overview')->assertStatus(200);
    }

    public function test_reset_is_recorded_in_master_activity(): void
    {
        Mail::fake();
        $this->resetWith($this->requestCode(), self::NEW_PASSWORD);

        $this->assertDatabaseHas('sp_master_activity', [
            'master_admin_id' => $this->master->id,
            'action' => 'master.password_reset',
        ]);
    }

    // ------------------------------------------------------------ helpers

    /** Ask for a reset code and read it out of the sent mailable. */
    private function requestCode(): string
    {
        $this->postJson('/api/admin/auth/forgot', ['email' => self::MASTER_EMAIL])->assertStatus(200);

        $code = null;
        Mail::assertSent(MasterPasswordResetCode::class, function (MasterPasswordResetCode $mail) use (&$code) {
            $code = $mail->code;

            return true;
        });

        return $code;
    }

    private function resetWith(string $code, string $password): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/admin/auth/reset', [
            'email' => self::MASTER_EMAIL,
            'code' => $code,
            'password' => $password,
            'password_confirmation' => $password,
        ]);
    }
}
