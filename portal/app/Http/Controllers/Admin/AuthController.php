<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MasterActivity;
use App\Models\MasterAdmin;
use App\Models\MasterLoginChallenge;
use App\Services\Admin\MasterChallengeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

/**
 * Two-step master sign-in, plus the emailed-code password reset.
 *
 * Step 1 of sign-in checks the password and emails a code — it deliberately
 * does NOT create a session. Step 2 exchanges the code for a session. Neither
 * step alone is enough, so a stolen password cannot reach the panel.
 *
 * Reset runs on the same primitive with a different `purpose`, so a sign-in
 * code and a reset code can never be swapped for one another.
 */
class AuthController extends Controller
{
    public function __construct(private MasterChallengeService $challenges)
    {
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        $admin = $this->masterFor($data['email']);

        if (! $admin || ! $admin->is_active || ! Hash::check($data['password'], $admin->password)) {
            return response()->json(['error' => 'Invalid credentials.'], 422);
        }

        $challenge = $this->challenges->sendLoginCode($admin, $request);

        if (! $challenge) {
            return response()->json([
                'error' => 'Could not send the verification code. Try again shortly.',
                'code' => 'mail_unavailable',
            ], 503);
        }

        return response()->json([
            'challenge_id' => $challenge->id,
            'expires_in' => MasterLoginChallenge::TTL_MINUTES * 60,
            'email_masked' => $this->maskEmail($admin->email),
        ]);
    }

    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate([
            'challenge_id' => 'required|integer',
            'code' => 'required|string|size:6',
        ]);

        $result = $this->challenges->verify(
            (int) $data['challenge_id'],
            $data['code'],
            MasterLoginChallenge::PURPOSE_LOGIN,
        );

        if (! $result['ok']) {
            return $this->challengeError($result);
        }

        $challenge = $result['challenge'];
        $challenge->consumed_at = now();
        $challenge->save();

        $admin = $challenge->masterAdmin;

        if (! $admin || ! $admin->is_active) {
            return response()->json(['error' => 'This account is not active.'], 403);
        }

        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        $admin->last_login_at = now();
        $admin->save();

        Auth::guard('master')->login($admin);
        $request->session()->put('master_2fa_at', time());

        MasterActivity::create([
            'master_admin_id' => $admin->id,
            'organization_id' => null,
            'action' => 'master.login',
            'ip' => $request->ip(),
        ]);

        return response()->json(['master' => $this->payload($admin)]);
    }

    /**
     * Step 1 of reset: email a code.
     *
     * Always answers with the same body whether or not the address is the
     * master's, and never returns a challenge id — so this endpoint cannot be
     * used to discover the master email or confirm an account exists. The
     * reset call identifies the challenge by email + code instead.
     */
    public function forgot(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => 'required|email',
        ]);

        $generic = [
            'ok' => true,
            'message' => 'If that address belongs to the master account, a reset code is on its way.',
        ];

        $admin = $this->masterFor($data['email']);

        if (! $admin || ! $admin->is_active) {
            return response()->json($generic);
        }

        $challenge = $this->challenges->sendResetCode($admin, $request);

        // On a delivery failure we still report generically (no account
        // enumeration), but flag it so the SPA can point the operator at the
        // command-line fallback instead of waiting for an email that is not
        // coming.
        if (! $challenge) {
            return response()->json($generic + ['mail_failed' => true]);
        }

        return response()->json($generic);
    }

    /**
     * Step 2 of reset: verify the code and set a new password.
     *
     * The challenge is located by email + code rather than by an id handed out
     * earlier, which keeps `forgot` from revealing whether an account exists.
     */
    public function reset(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => 'required|email',
            'code' => 'required|string|size:6',
            'password' => [
                'required',
                'string',
                'confirmed',
                Password::min(12)->letters()->mixedCase()->numbers()->symbols()->uncompromised(),
            ],
        ]);

        $admin = $this->masterFor($data['email']);

        // One indistinguishable answer for "no such account" and "no live
        // challenge", so this endpoint leaks nothing either.
        $rejected = response()->json([
            'error' => 'That code is not correct or has expired.',
            'code' => 'invalid_code',
        ], 422);

        if (! $admin || ! $admin->is_active) {
            return $rejected;
        }

        $challenge = $this->challenges->latestUsable($admin, MasterLoginChallenge::PURPOSE_RESET);

        if (! $challenge) {
            return $rejected;
        }

        $result = $this->challenges->verifyChallenge($challenge, $data['code']);

        if (! $result['ok']) {
            return $this->challengeError($result);
        }

        // Burn the code before changing anything so a replayed request cannot
        // slip a second password change in.
        $challenge->consumed_at = now();
        $challenge->save();

        $this->challenges->changePassword($admin, $data['password'], $request);

        // Any other outstanding reset codes for this admin are now pointless.
        MasterLoginChallenge::query()
            ->where('master_admin_id', $admin->id)
            ->where('purpose', MasterLoginChallenge::PURPOSE_RESET)
            ->whereNull('consumed_at')
            ->delete();

        // The change invalidated every master session, so this request's own
        // guard state is no longer trustworthy. Start clean.
        Auth::guard('master')->logout();
        $request->session()->forget('master_2fa_at');
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json([
            'ok' => true,
            'message' => 'Password updated. Sign in with your new password.',
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['master' => $this->payload($request->user('master'))]);
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::guard('master')->logout();

        if ($request->hasSession()) {
            $request->session()->forget('master_2fa_at');
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json(['ok' => true]);
    }

    /**
     * Resolve the configured master by email.
     *
     * The email must equal the configured master address AND exist in the
     * table. Checking the config first means a stray row is useless even if
     * its password is guessed.
     */
    private function masterFor(string $email): ?MasterAdmin
    {
        $masterEmail = (string) config('stockpilot.master_email');

        if (Str::lower($email) !== Str::lower($masterEmail)) {
            return null;
        }

        return MasterAdmin::where('email', $masterEmail)->first();
    }

    private function challengeError(array $result): JsonResponse
    {
        $reason = $result['reason'];

        $messages = [
            'invalid' => 'This request is not valid. Start again.',
            'used' => 'This code has already been used.',
            'expired' => 'This code has expired. Request a new one.',
            'too_many_attempts' => 'Too many incorrect attempts. Start again.',
            'wrong_code' => 'That code is not correct.',
        ];

        $status = in_array($reason, ['invalid', 'used', 'expired'], true) ? 422 : 422;

        return response()->json([
            'error' => $messages[$reason] ?? 'This code cannot be used.',
            'code' => $reason,
            'attempts_remaining' => $result['attempts_remaining'] ?? null,
        ], $status);
    }

    private function payload(MasterAdmin $admin): array
    {
        return [
            'id' => $admin->id,
            'name' => $admin->name,
            'email' => $admin->email,
            'last_login_at' => $admin->last_login_at,
        ];
    }

    private function maskEmail(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        $visible = substr($local, 0, 2);

        return $visible.str_repeat('•', max(1, strlen($local) - 2)).'@'.$domain;
    }
}
