<?php

use App\Http\Controllers\Admin\ActivityController as AdminActivityController;
use App\Http\Controllers\Admin\AuthController as AdminAuthController;
use App\Http\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Admin\OrganizationController as AdminOrganizationController;
use App\Http\Controllers\Admin\UserController as AdminUserController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Master admin API
|--------------------------------------------------------------------------
| Registered on the `web` group rather than under Sanctum's `api` group on
| purpose: this is a same-origin session application, not a token API.
| Sanctum only starts a session for requests whose Origin/Referer it
| recognises as stateful, which would leave the panel's GET requests without
| a session under a strict referrer policy. The `web` stack gives it
| StartSession + cookie encryption + CSRF unconditionally, and the `master`
| guard reads that session.
|
| The path stays under /api/ so the SPA's api helpers work unchanged, and
| bootstrap/app.php renders JSON for anything under api/*.
*/
Route::prefix('api/admin')->group(function () {
    Route::prefix('auth')->group(function () {
        Route::post('login', [AdminAuthController::class, 'login'])->middleware('throttle:5,1');
        Route::post('verify', [AdminAuthController::class, 'verify'])->middleware('throttle:10,1');

        // Password reset. Strict limits: `forgot` sends email and is the
        // enumeration surface, `reset` is the brute-force surface. They are
        // throttled separately so hammering one cannot lock out the other.
        Route::post('forgot', [AdminAuthController::class, 'forgot'])->middleware('throttle:3,1');
        Route::post('reset', [AdminAuthController::class, 'reset'])->middleware('throttle:6,1');

        Route::get('me', [AdminAuthController::class, 'me'])->middleware(['auth:master', 'master.2fa']);
        Route::post('logout', [AdminAuthController::class, 'logout'])->middleware('auth:master');
    });

    Route::middleware(['auth:master', 'master.2fa'])->group(function () {
        Route::get('overview', [AdminDashboardController::class, 'overview']);

        Route::get('organizations', [AdminOrganizationController::class, 'index']);
        Route::get('organizations/{organization}', [AdminOrganizationController::class, 'show']);
        Route::patch('organizations/{organization}/status', [AdminOrganizationController::class, 'status']);
        Route::get('organizations/{organization}/activity', [AdminOrganizationController::class, 'activity']);
        Route::patch('organizations/{organization}/users/{user}/active', [AdminUserController::class, 'setActive']);

        Route::get('activity', [AdminActivityController::class, 'index']);
    });
});

/*
|--------------------------------------------------------------------------
| Master panel shell
|--------------------------------------------------------------------------
| A separate React bundle. Must be registered BEFORE the SPA catch-all below,
| which would otherwise swallow /admin.
*/
Route::get('/admin/{any?}', function () {
    return view('admin');
})->where('any', '.*');

// Serve the single-build React SPA for every non-API GET request.
Route::get('/{any}', function (Request $request) {
    if ($request->is('api/*') || $request->is('sanctum/*')) {
        abort(404);
    }

    return view('app');
})->where('any', '.*');
