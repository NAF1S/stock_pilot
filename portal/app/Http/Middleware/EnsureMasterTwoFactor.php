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
 *
 * It also rejects sessions established before the master's credentials last
 * changed. That check is what makes a password reset revoke every other
 * master session on every session driver — the database rows are deleted too,
 * but file/cookie/redis sessions can only be invalidated this way.
 */
class EnsureMasterTwoFactor
{
    public function handle(Request $request, Closure $next): Response
    {
        $session = $request->session();

        $stamp = (int) $session->get('master_2fa_at', 0);
        $lifetime = (int) config('stockpilot.master_2fa_lifetime_minutes', 720) * 60;

        $admin = Auth::guard('master')->user();

        $stale = $admin && $admin->rejectsSessionStamp($stamp);
        $expired = $stamp === 0 || (time() - $stamp) > $lifetime;

        if ($stale || $expired) {
            Auth::guard('master')->logout();
            $session->forget('master_2fa_at');

            return response()->json([
                'error' => 'Second-factor verification required.',
                'code' => 'master_2fa_required',
            ], 401);
        }

        return $next($request);
    }
}
