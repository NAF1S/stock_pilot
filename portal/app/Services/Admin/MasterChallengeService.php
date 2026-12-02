<?php

namespace App\Services\Admin;

use App\Mail\MasterLoginCode;
use App\Mail\MasterPasswordChanged;
use App\Mail\MasterPasswordResetCode;
use App\Models\MasterActivity;
use App\Models\MasterAdmin;
use App\Models\MasterLoginChallenge;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Issues and burns one-time codes for the master panel.
 *
 * Security properties, all of which matter:
 *  - the six digits are only ever hashed at rest (bcrypt), single use;
 *  - challenges are segregated by `purpose`, so a sign-in code cannot be spent
 *    on a password reset and vice versa;
 *  - issuing a new code kills the caller's outstanding codes of that purpose;
 *  - success/failure of *sending* is reported honestly, and a code that could
 *    not be delivered is destroyed rather than left dangling;
 *  - changing a password revokes every master session and API token, so a
 *    stolen cookie cannot outlive the rotation that was meant to end it.
 */
class MasterChallengeService
{
    /**
     * Create a challenge for the given purpose.
     *
     * Returns the code so the caller can email it. The code never exists in
     * the database in plaintext.
     *
     * @return array{challenge: MasterLoginChallenge, code: string}
     */
    public function issue(MasterAdmin $admin, string $purpose, Request $request): array
    {
        // Supersede any live challenge of the same purpose for this admin.
        MasterLoginChallenge::query()
            ->where('master_admin_id', $admin->id)
            ->where('purpose', $purpose)
            ->whereNull('consumed_at')
            ->delete();

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        $challenge = MasterLoginChallenge::create([
            'master_admin_id' => $admin->id,
            'purpose' => $purpose,
            'code_hash' => Hash::make($code),
            'expires_at' => now()->addMinutes(MasterLoginChallenge::TTL_MINUTES),
            'ip' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 255),
        ]);

        return ['challenge' => $challenge, 'code' => $code];
    }

    /**
     * Send the sign-in code. Returns false when delivery failed (the challenge
     * is destroyed in that case so no undeliverable code is left behind).
     */
    public function sendLoginCode(MasterAdmin $admin, Request $request): ?MasterLoginChallenge
    {
        ['challenge' => $challenge, 'code' => $code] = $this->issue(
            $admin,
            MasterLoginChallenge::PURPOSE_LOGIN,
            $request,
        );

        try {
            Mail::to($admin->email)->send(new MasterLoginCode($code, MasterLoginChallenge::TTL_MINUTES));
        } catch (\Throwable $e) {
            $challenge->delete();
            report($e);

            return null;
        }

        return $challenge;
    }

    public function sendResetCode(MasterAdmin $admin, Request $request): ?MasterLoginChallenge
    {
        ['challenge' => $challenge, 'code' => $code] = $this->issue(
            $admin,
            MasterLoginChallenge::PURPOSE_RESET,
            $request,
        );

        try {
            Mail::to($admin->email)->send(new MasterPasswordResetCode($code, MasterLoginChallenge::TTL_MINUTES));
        } catch (\Throwable $e) {
            $challenge->delete();
            report($e);

            return null;
        }

        return $challenge;
    }

    /**
     * Resolve and validate a challenge for the given purpose by id.
     *
     * @return array{ok: bool, challenge?: MasterLoginChallenge, reason?: string, attempts_remaining?: int}
     */
    public function verify(int $challengeId, string $code, string $purpose): array
    {
        $challenge = MasterLoginChallenge::find($challengeId);

        if (! $challenge || ! $challenge->hasPurpose($purpose)) {
            // Same answer for "missing" and "wrong purpose" so this cannot be
            // used to probe which challenge ids exist for a purpose.
            return ['ok' => false, 'reason' => 'invalid'];
        }

        return $this->verifyChallenge($challenge, $code);
    }

    /**
     * The newest still-usable challenge of a purpose for this admin.
     *
     * Used by the reset flow, which identifies its challenge by email rather
     * than by an id returned from `forgot` (returning an id there would reveal
     * whether the account exists).
     */
    public function latestUsable(MasterAdmin $admin, string $purpose): ?MasterLoginChallenge
    {
        return MasterLoginChallenge::query()
            ->where('master_admin_id', $admin->id)
            ->where('purpose', $purpose)
            ->whereNull('consumed_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Validate a code against an already-resolved challenge.
     *
     * @return array{ok: bool, challenge?: MasterLoginChallenge, reason?: string, attempts_remaining?: int}
     */
    public function verifyChallenge(MasterLoginChallenge $challenge, string $code): array
    {
        if ($challenge->isConsumed()) {
            return ['ok' => false, 'reason' => 'used'];
        }

        if ($challenge->isExpired()) {
            return ['ok' => false, 'reason' => 'expired'];
        }

        if ($challenge->isExhausted()) {
            return ['ok' => false, 'reason' => 'too_many_attempts'];
        }

        if (! Hash::check($code, $challenge->code_hash)) {
            $challenge->increment('attempts');

            return [
                'ok' => false,
                'reason' => 'wrong_code',
                'attempts_remaining' => max(0, MasterLoginChallenge::MAX_ATTEMPTS - $challenge->attempts),
            ];
        }

        return ['ok' => true, 'challenge' => $challenge];
    }

    /**
     * Replace the master password and terminate every existing master session.
     *
     * @return array{revoked_sessions: int, revoked_tokens: int}
     */
    public function changePassword(MasterAdmin $admin, string $plainPassword, Request $request): array
    {
        $admin->forceFill([
            'password' => $plainPassword, // hashed by the model cast
            'remember_token' => Str::random(60),
            // Invalidates every master session established before now, on any
            // session driver. See EnsureMasterTwoFactor.
            'credentials_changed_at' => now(),
        ])->save();

        $revokedSessions = $this->revokeMasterSessions();
        $revokedTokens = $this->revokeMasterTokens($admin);

        MasterActivity::create([
            'master_admin_id' => $admin->id,
            'organization_id' => null,
            'action' => 'master.password_reset',
            'ip' => $request->ip(),
        ]);

        try {
            Mail::to($admin->email)->send(new MasterPasswordChanged(
                changedAt: now()->toDayDateTimeString(),
                ip: $request->ip(),
            ));
        } catch (\Throwable $e) {
            // The password change already succeeded; a failed receipt must not
            // roll it back or surface as an error to the user.
            report($e);
        }

        return ['revoked_sessions' => $revokedSessions, 'revoked_tokens' => $revokedTokens];
    }

    /**
     * Delete every stored session row that belongs to the master guard.
     *
     * Tenants are untouched: only master logins ever write the guard-specific
     * `login_master_<sha1>` key, so matching on it cannot catch a tenant
     * session. Only the database driver stores sessions where we can reach
     * them; driver/array sessions are already scoped to the request.
     *
     * The payload is JSON (see config/session.php `serialization`), so all
     * active drivers serialise identically and no unserialize() is needed.
     * Rows are filtered in PHP rather than with a LIKE, because the exact
     * escaping of the key inside a JSON payload varies by database driver.
     */
    public function revokeMasterSessions(): int
    {
        if (config('session.driver') !== 'database') {
            return 0;
        }

        $table = (string) config('session.table', 'sessions');

        if (! Schema::hasTable($table)) {
            return 0;
        }

        $needle = 'login_master_'.sha1(SessionGuard::class);

        $ids = DB::table($table)
            ->select(['id', 'payload'])
            ->get()
            ->filter(fn ($row) => is_string($row->payload) && str_contains($row->payload, $needle))
            ->pluck('id')
            ->all();

        if ($ids === []) {
            return 0;
        }

        return DB::table($table)->whereIn('id', $ids)->delete();
    }

    public function revokeMasterTokens(MasterAdmin $admin): int
    {
        if (! Schema::hasTable('personal_access_tokens')) {
            return 0;
        }

        return PersonalAccessToken::query()
            ->where('tokenable_type', MasterAdmin::class)
            ->where('tokenable_id', $admin->id)
            ->delete();
    }
}
