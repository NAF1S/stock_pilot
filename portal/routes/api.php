<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\ForecastController;
use App\Http\Controllers\Api\ItemController;
use App\Http\Controllers\Api\Marketplace\CatalogController as MarketplaceCatalogController;
use App\Http\Controllers\Api\Marketplace\OfferController as MarketplaceOfferController;
use App\Http\Controllers\Api\Marketplace\PurchaseController as MarketplacePurchaseController;
use App\Http\Controllers\Api\Marketplace\ReplenishmentRuleController as MarketplaceReplenishmentRuleController;
use App\Http\Controllers\Api\Marketplace\ReviewController as MarketplaceReviewController;
use App\Http\Controllers\Api\Marketplace\SaleController as MarketplaceSaleController;
use App\Http\Controllers\Api\Marketplace\SourcingController as MarketplaceSourcingController;
use App\Http\Controllers\Api\MovementController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\SettingController;
use App\Http\Controllers\Api\SetupController;
use App\Http\Controllers\Api\StoreController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\WebhookController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Setup (no auth) — self-install wizard
|--------------------------------------------------------------------------
*/
Route::prefix('setup')->group(function () {
    Route::get('status', [SetupController::class, 'status']);
    Route::post('database', [SetupController::class, 'configureDatabase']);
    Route::post('admin', [SetupController::class, 'createAdmin']);
});

/*
|--------------------------------------------------------------------------
| Auth
|--------------------------------------------------------------------------
*/
Route::prefix('auth')->group(function () {
    Route::post('register', [AuthController::class, 'register']);
    Route::post('login', [AuthController::class, 'login']);

    // Password reset — throttled per IP on top of the broker's own per-account
    // 60s throttle, since both endpoints are unauthenticated.
    Route::post('forgot', [AuthController::class, 'sendResetLink'])->middleware('throttle:6,1');
    Route::post('reset', [AuthController::class, 'resetPassword'])->middleware('throttle:10,1');

    Route::get('me', [AuthController::class, 'me'])->middleware('auth:sanctum');
    Route::post('logout', [AuthController::class, 'logout'])->middleware('auth:sanctum');
});

/*
|--------------------------------------------------------------------------
| Plugin-facing webhooks (Store API key + HMAC auth)
|--------------------------------------------------------------------------
*/
Route::middleware(['store.key'])->prefix('webhooks')->group(function () {
    Route::post('orders', [WebhookController::class, 'orders'])->middleware('throttle:120,1');
    Route::post('products', [WebhookController::class, 'products'])->middleware('throttle:120,1');
    Route::post('traffic', [WebhookController::class, 'traffic'])->middleware('throttle:240,1');
    Route::post('health', [WebhookController::class, 'health']);
    Route::get('test', [WebhookController::class, 'test']);
});

/*
|--------------------------------------------------------------------------
| Authenticated SPA API (cookie session via Sanctum)
|--------------------------------------------------------------------------
| Every route here also requires an approved organization (`org.active`).
| `auth/me` and `auth/logout` sit above this group so the SPA can always read
| its own status and sign out even while blocked.
*/
Route::middleware(['auth:sanctum', 'org.active'])->group(function () {

    Route::get('dashboard', [DashboardController::class, 'index']);

    // Users — admin only
    Route::middleware(['role:admin'])->prefix('users')->group(function () {
        Route::get('/', [UserController::class, 'index']);
        Route::post('/', [UserController::class, 'store']);
        Route::get('{user}', [UserController::class, 'show']);
        Route::put('{user}', [UserController::class, 'update']);
        Route::delete('{user}', [UserController::class, 'destroy']);
        Route::patch('{user}/role', [UserController::class, 'role']);
        Route::patch('{user}/activate', [UserController::class, 'activate']);
        Route::patch('{user}/deactivate', [UserController::class, 'deactivate']);
    });

    // Items — manager can edit, staff can view/adjust
    Route::prefix('items')->group(function () {
        Route::get('/', [ItemController::class, 'index']);
        Route::get('low-stock', [ItemController::class, 'lowStock']);
        Route::get('{item}', [ItemController::class, 'show']);
        Route::get('{item}/movements', [ItemController::class, 'movements']);
        Route::get('{item}/reservations', [ItemController::class, 'reservations']);
        Route::get('{item}/value-history', [ItemController::class, 'valueHistory']);
        Route::post('/', [ItemController::class, 'store'])->middleware('role:manager,admin');
        Route::put('{item}', [ItemController::class, 'update'])->middleware('role:manager,admin');
        Route::delete('{item}', [ItemController::class, 'destroy'])->middleware('role:admin');
        Route::post('{item}/adjust', [ItemController::class, 'adjust']);
    });

    // Categories
    Route::prefix('categories')->group(function () {
        Route::get('/', [CategoryController::class, 'index']);
        Route::post('/', [CategoryController::class, 'store'])->middleware('role:manager,admin');
        Route::put('{category}', [CategoryController::class, 'update'])->middleware('role:manager,admin');
        Route::delete('{category}', [CategoryController::class, 'destroy'])->middleware('role:admin');
    });

    // Products (BOM)
    Route::prefix('products')->group(function () {
        Route::get('/', [ProductController::class, 'index']);
        Route::get('{product}', [ProductController::class, 'show']);
        Route::get('{product}/bom', [ProductController::class, 'bom']);
        Route::get('{product}/reservations', [ProductController::class, 'reservations']);
        Route::put('{product}/bom', [ProductController::class, 'saveBom'])->middleware('role:manager,admin');
        Route::get('{product}/cost-summary', [ProductController::class, 'costSummary']);
        Route::get('{product}/validate', [ProductController::class, 'validate']);
        Route::post('/', [ProductController::class, 'store'])->middleware('role:manager,admin');
        Route::put('{product}', [ProductController::class, 'update'])->middleware('role:manager,admin');
        Route::post('{product}/adjust', [ProductController::class, 'adjust'])->middleware('role:manager,admin');
        Route::delete('{product}', [ProductController::class, 'destroy'])->middleware('role:admin');
    });

    // Orders
    Route::prefix('orders')->group(function () {
        Route::post('bulk', [OrderController::class, 'bulk'])->middleware('role:manager,admin');
        Route::get('/', [OrderController::class, 'index']);
        Route::get('{order}', [OrderController::class, 'show']);
        Route::get('{order}/components', [OrderController::class, 'components']);
        Route::get('{order}/movements', [OrderController::class, 'movements']);
        Route::post('{order}/recompute', [OrderController::class, 'recompute']);
        Route::post('{order}/reprocess', [OrderController::class, 'reprocess'])->middleware('role:manager,admin');
        Route::post('{order}/reserve', [OrderController::class, 'reserve'])->middleware('role:manager,admin');
        Route::post('{order}/confirm', [OrderController::class, 'confirm'])->middleware('role:manager,admin');
        Route::post('{order}/release', [OrderController::class, 'release'])->middleware('role:manager,admin');
        Route::post('{order}/confirm-no-deduct', [OrderController::class, 'confirmNoDeduct'])->middleware('role:manager,admin');
        Route::delete('{order}', [OrderController::class, 'destroy'])->middleware('role:admin');
    });

    // Activity ledger & movement analytics — every movement for items & products
    Route::get('movements/analytics', [MovementController::class, 'analytics']);
    Route::get('movements', [MovementController::class, 'index']);

    // Reports
    Route::prefix('reports')->group(function () {
        Route::get('asset-value', [ReportController::class, 'assetValue']);
        Route::get('consumption', [ReportController::class, 'consumption']);
        Route::get('orders', [ReportController::class, 'orders']);
        Route::get('low-stock', [ReportController::class, 'lowStock']);
        Route::get('unmapped-order-items', [ReportController::class, 'unmappedOrderItems']);
    });

    // Stores (connections) — manager+ can view; admin can manage
    Route::prefix('stores')->group(function () {
        Route::get('/', [StoreController::class, 'index'])->middleware('role:manager,admin');
        Route::post('/', [StoreController::class, 'store'])->middleware('role:admin');
        Route::put('{store}', [StoreController::class, 'update'])->middleware('role:admin');
        Route::delete('{store}', [StoreController::class, 'destroy'])->middleware('role:admin');
        Route::post('{store}/rotate-key', [StoreController::class, 'rotateKey'])->middleware('role:admin');
        Route::post('{store}/revoke', [StoreController::class, 'revoke'])->middleware('role:admin');
        Route::get('{store}/health', [StoreController::class, 'health'])->middleware('role:manager,admin');
    });

    // ------------------------------------------------------------------
    // Supply Network (B2B marketplace)
    // ------------------------------------------------------------------
    // Cross-organization reads are scoped by MarketplacePartyContext, not by the
    // tenant global scope: a buyer must read a seller's offer, and a supply order
    // belongs to two organizations. Mutations are role-gated here and re-checked
    // by the controllers/service layer.
    Route::prefix('marketplace')->group(function () {
        // Buyer discovery
        Route::get('offers', [MarketplaceCatalogController::class, 'offers']);
        Route::get('offers/{publicId}', [MarketplaceCatalogController::class, 'offer']);
        Route::get('suppliers', [MarketplaceCatalogController::class, 'suppliers']);
        Route::get('suppliers/{organizationId}', [MarketplaceCatalogController::class, 'supplier']);
        Route::get('offer-images/{publicId}', [MarketplaceCatalogController::class, 'image']);
        Route::post('offers/{publicId}/contact-click', [MarketplaceCatalogController::class, 'contactClick'])
            ->middleware('throttle:30,1');
    });

    // Selling (supplier side)
    Route::prefix('selling')->group(function () {
        Route::get('profile', [MarketplaceOfferController::class, 'profile'])->middleware('role:manager,admin');
        Route::put('profile', [MarketplaceOfferController::class, 'updateProfile'])->middleware('role:manager,admin');

        Route::get('offers', [MarketplaceOfferController::class, 'index'])->middleware('role:manager,admin');
        Route::get('listable', [MarketplaceOfferController::class, 'listable'])->middleware('role:manager,admin');
        Route::post('offers', [MarketplaceOfferController::class, 'store'])->middleware('role:manager,admin');
        Route::put('offers/{publicId}', [MarketplaceOfferController::class, 'update'])->middleware('role:manager,admin');
        Route::post('offers/{publicId}/publish', [MarketplaceOfferController::class, 'publish'])->middleware('role:manager,admin');
        Route::post('offers/{publicId}/pause', [MarketplaceOfferController::class, 'pause'])->middleware('role:manager,admin');
        Route::post('offers/{publicId}/archive', [MarketplaceOfferController::class, 'archive'])->middleware('role:manager,admin');
        Route::post('offers/{publicId}/refresh-image', [MarketplaceOfferController::class, 'refreshImage'])->middleware('role:manager,admin');

        Route::get('orders', [MarketplaceSaleController::class, 'index'])->middleware('role:manager,admin');
        Route::get('orders/{publicId}', [MarketplaceSaleController::class, 'show'])->middleware('role:manager,admin');
        Route::get('orders/{publicId}/availability', [MarketplaceSaleController::class, 'availability'])->middleware('role:manager,admin');
        Route::post('orders/{publicId}/accept', [MarketplaceSaleController::class, 'accept'])->middleware('role:manager,admin');
        Route::post('orders/{publicId}/counter', [MarketplaceSaleController::class, 'counter'])->middleware('role:manager,admin');
        Route::post('orders/{publicId}/decline', [MarketplaceSaleController::class, 'decline'])->middleware('role:manager,admin');
        Route::post('orders/{publicId}/cancel', [MarketplaceSaleController::class, 'cancel'])->middleware('role:manager,admin');
        Route::post('orders/{publicId}/ship', [MarketplaceSaleController::class, 'ship'])
            ->middleware(['role:manager,admin', 'throttle:60,1']);
    });

    // Sourcing (buyer planning)
    Route::prefix('sourcing')->group(function () {
        Route::get('plans', [MarketplaceSourcingController::class, 'plans']);
        Route::post('plans/compute', [MarketplaceSourcingController::class, 'compute'])->middleware('role:manager,admin');
        Route::get('plans/{publicId}/options', [MarketplaceSourcingController::class, 'options']);

        Route::get('rules', [MarketplaceReplenishmentRuleController::class, 'index'])->middleware('role:manager,admin');
        Route::post('rules', [MarketplaceReplenishmentRuleController::class, 'store'])->middleware('role:manager,admin');
        Route::put('rules/{id}', [MarketplaceReplenishmentRuleController::class, 'update'])->middleware('role:manager,admin');
        Route::delete('rules/{id}', [MarketplaceReplenishmentRuleController::class, 'destroy'])->middleware('role:admin');
        Route::post('rules/{id}/preview', [MarketplaceReplenishmentRuleController::class, 'preview'])->middleware('role:manager,admin');
        Route::post('rules/{id}/pause', [MarketplaceReplenishmentRuleController::class, 'pause'])->middleware('role:manager,admin');
        Route::post('rules/pause-all', [MarketplaceReplenishmentRuleController::class, 'pauseAll'])->middleware('role:admin');
        Route::get('rules/{id}/runs', [MarketplaceReplenishmentRuleController::class, 'runs'])->middleware('role:manager,admin');
    });

    // Purchases (buyer orders and receipts)
    Route::prefix('purchases')->group(function () {
        Route::get('/', [MarketplacePurchaseController::class, 'index']);
        Route::post('send', [MarketplacePurchaseController::class, 'send'])->middleware('role:manager,admin');
        Route::get('{publicId}', [MarketplacePurchaseController::class, 'show']);
        Route::get('{publicId}/targets', [MarketplacePurchaseController::class, 'targets'])->middleware('role:manager,admin');
        Route::post('{publicId}/accept-counter', [MarketplacePurchaseController::class, 'acceptCounter'])->middleware('role:manager,admin');
        Route::post('{publicId}/cancel', [MarketplacePurchaseController::class, 'cancel'])->middleware('role:manager,admin');
        Route::post('{publicId}/payment', [MarketplacePurchaseController::class, 'payment'])->middleware('role:manager,admin');
        Route::post('{publicId}/receipts', [MarketplacePurchaseController::class, 'receive'])
            ->middleware(['role:manager,admin', 'throttle:60,1']);
        Route::post('{publicId}/review', [MarketplaceReviewController::class, 'store'])
            ->middleware(['role:manager,admin', 'throttle:10,1']);
    });

    // Supplier reviews (public to the authenticated network)
    Route::get('marketplace/suppliers/{organizationId}/reviews', [MarketplaceReviewController::class, 'index']);

    // Settings
    Route::prefix('settings')->group(function () {
        Route::get('/', [SettingController::class, 'show'])->middleware('role:manager,admin');
        Route::put('/', [SettingController::class, 'update'])->middleware('role:manager,admin');
        Route::post('test-email', [SettingController::class, 'testEmail'])->middleware('role:manager,admin');
    });

    // AI Forecasting & ML Predictive Intelligence
    Route::prefix('forecasts')->group(function () {
        Route::get('summary', [ForecastController::class, 'summary']);
        Route::get('risks', [ForecastController::class, 'risks']);
        Route::get('recommendations', [ForecastController::class, 'recommendations']);
        Route::post('recommendations/{id}/action', [ForecastController::class, 'updateRecommendation'])->middleware('role:manager,admin');
        Route::post('compute', [ForecastController::class, 'compute'])->middleware('role:manager,admin');
        Route::get('compute/{run}', [ForecastController::class, 'computeStatus'])->middleware('role:manager,admin');
        Route::get('pipeline', [ForecastController::class, 'pipeline']);
        Route::get('discontinued', [ForecastController::class, 'discontinued']);
        Route::post('discontinued', [ForecastController::class, 'toggleDiscontinued'])->middleware('role:manager,admin');
        Route::get('index', [ForecastController::class, 'forecastIndex']);
        Route::get('demand', [ForecastController::class, 'demand']);
    });
});
