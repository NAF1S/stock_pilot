<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks the tenant API unless the caller's organization has been approved.
 *
 * Without this, a held or pending workspace keeps full access until its
 * session happens to expire. Status is read from the already-loaded relation
 * when possible to avoid a query per request.
 */
class EnsureOrganizationActive
{
    private const MESSAGES = [
        'pending' => 'Your workspace is awaiting approval from our team.',
        'on_hold' => 'Your workspace is on hold. Contact us to restore access.',
        'cancelled' => 'Your subscription has been cancelled.',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('web')->user() ?? $request->user();
        $org = $user?->organization;

        if (! $org) {
            return response()->json([
                'error' => 'No workspace is attached to this account.',
                'code' => 'org_missing',
            ], 403);
        }

        if ($org->isUsable()) {
            return $next($request);
        }

        $status = $org->status ?: 'pending';

        return response()->json([
            'error' => self::MESSAGES[$status] ?? 'This workspace is not active.',
            'code' => 'org_'.$status,
            'reason' => $org->status_reason,
        ], 403);
    }
}
