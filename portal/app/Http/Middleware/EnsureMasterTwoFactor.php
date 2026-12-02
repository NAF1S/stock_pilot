<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Requires a *verified* master session, not merely a password check.
 *
 * Logging in with a password only creates a challenge; only a correct emailed
 * code stamps `master_2fa_at` into the session. Anything older than the
 * configured lifetime forces a fresh second factor.
 */
class EnsureMasterTwoFactor
{
    public function handle(Request $request, Closure $next): Response
    {
        $verifiedAt = (int) $request->session()->get('master_2fa_at', 0);
        $lifetime = (int) config('stockpilot.master_2fa_lifetime_minutes', 720) * 60;

        if ($verifiedAt === 0 || (time() - $verifiedAt) > $lifetime) {
            Auth::guard('master')->logout();

            return response()->json([
                'error' => 'Second-factor verification required.',
                'code' => 'master_2fa_required',
            ], 401);
        }

        return $next($request);
    }
}
