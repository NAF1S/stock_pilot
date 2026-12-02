<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\MasterLoginCode;
use App\Models\MasterActivity;
use App\Models\MasterAdmin;
use App\Models\MasterLoginChallenge;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Two-step master sign-in.
 *
 * Step 1 checks the password and emails a six-digit code — it deliberately
 * does NOT create a session. Step 2 exchanges the code for a session. Neither
 * step alone is enough, so a stolen password cannot reach the panel.
 */
class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        // Independent gate: even a row in sp_master_admins with the right
        // password is useless unless the email is the configured master.
        $masterEmail = (string) config('stockpilot.master_email');
        if (Str::lower($data['email']) !== Str::lower($masterEmail)) {
            return response()->json(['error' => 'Invalid credentials.'], 422);
        }

        $admin = MasterAdmin::where('email', $masterEmail)->first();

        if (! $admin || ! $admin->is_active || ! Hash::check($data['password'], $admin->password)) {
            return response()->json(['error' => 'Invalid credentials.'], 422);
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        // Any earlier live challenge for this admin is superseded.
        MasterLoginChallenge::where('master_admin_id', $admin->id)
            ->whereNull('consumed_at')
            ->delete();

        $challenge = MasterLoginChallenge::create([
            'master_admin_id' => $admin->id,
            'code_hash' => Hash::make($code),
            'expires_at' => now()->addMinutes(MasterLoginChallenge::TTL_MINUTES),
            'ip' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 255),
        ]);

        try {
            Mail::to($admin->email)->send(new MasterLoginCode($code, MasterLoginChallenge::TTL_MINUTES));
        } catch (\Throwable $e) {
            // Never leave a challenge the operator cannot see the code for.
            $challenge->delete();
            report($e);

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

        $challenge = MasterLoginChallenge::find($data['challenge_id']);

        if (! $challenge) {
            return response()->json(['error' => 'This sign-in attempt has expired. Start again.'], 422);
        }

        if ($challenge->isConsumed()) {
            return response()->json(['error' => 'This code has already been used.'], 422);
        }

        if ($challenge->isExpired()) {
            return response()->json(['error' => 'This code has expired. Request a new one.'], 422);
        }

        if ($challenge->isExhausted()) {
            return response()->json([
                'error' => 'Too many incorrect attempts. Start the sign-in again.',
                'code' => 'too_many_attempts',
            ], 422);
        }

        if (! Hash::check($data['code'], $challenge->code_hash)) {
            $challenge->increment('attempts');

            $remaining = max(0, MasterLoginChallenge::MAX_ATTEMPTS - $challenge->attempts);

            return response()->json([
                'error' => 'That code is not correct.',
                'attempts_remaining' => $remaining,
            ], 422);
        }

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
