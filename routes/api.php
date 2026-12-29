<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CashController;
use App\Http\Controllers\Api\CashRegisterController;
use App\Http\Controllers\Api\CashSessionController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\CollectionRequestController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\KitchenController;
use App\Http\Controllers\Api\LogController;
use App\Http\Controllers\Api\MenuController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\PaymentNumberController;
use App\Http\Controllers\Api\PaymentsHistoryController;
use App\Http\Controllers\Api\PlatformController;
use App\Http\Controllers\Api\PlatformUserController;
use App\Http\Controllers\Api\PlatformTeamController;
use App\Http\Controllers\Api\ReceiptController;
use App\Http\Controllers\Api\RestaurantController;
use App\Http\Controllers\Api\RestaurantSettingsController;
use App\Http\Controllers\Api\StatsController;
use App\Http\Controllers\Api\SupplementController;
use App\Http\Controllers\Api\StockIngredientController;
use App\Http\Controllers\Api\StockAlertController;
use App\Http\Controllers\Api\StockMovementController;
use App\Http\Controllers\Api\StockRecipeController;
use App\Http\Controllers\Api\TableController;
use App\Http\Controllers\Api\UserController;
use Illuminate\Support\Facades\Route;

// Routes publiques
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:5,1');

// Routes protégées par token (sans middleware active/tenant)
Route::middleware(['auth:sanctum', 'impersonate'])->post('/logout', [AuthController::class, 'logout']);
Route::middleware(['auth:sanctum', 'active', 'impersonate'])->get('/me', [AuthController::class, 'me']);

// Administration de la plateforme SaaS (super_admin uniquement)
Route::middleware(['auth:sanctum', 'active', 'platform'])->prefix('platform')->group(function () {
    Route::get('/stats', [PlatformController::class, 'stats']);
    Route::get('/users', [PlatformUserController::class, 'index']);
    Route::post('/users', [PlatformUserController::class, 'store']);
    Route::patch('/users/{id}', [PlatformUserController::class, 'update']);
    Route::patch('/users/{id}/block', [PlatformUserController::class, 'block']);
    Route::patch('/users/{id}/unblock', [PlatformUserController::class, 'unblock']);
    Route::middleware('super_admin')->group(function () {
        Route::get('/logs', [PlatformController::class, 'logs']);
        Route::delete('/users/{id}', [PlatformUserController::class, 'destroy']);
        Route::delete('/restaurants/{restaurant}', [PlatformController::class, 'destroy']);
        Route::post('/team', [PlatformTeamController::class, 'store']);
        Route::post('/team/{id}', [PlatformTeamController::class, 'appoint']);
        Route::delete('/team/{id}', [PlatformTeamController::class, 'revoke']);
    });
    Route::post('/restaurants', [PlatformController::class, 'store']);
    Route::get('/restaurants', [PlatformController::class, 'index']);
    Route::get('/restaurants/{restaurant}', [PlatformController::class, 'show']);
    Route::patch('/restaurants/{restaurant}', [PlatformController::class, 'update']);
    Route::post('/restaurants/{restaurant}/impersonate', [PlatformController::class, 'impersonate']);
});

// Routes métier d'un restaurant (tenant uniquement)
Route::middleware(['auth:sanctum', 'active', 'impersonate', 'tenant'])->group(function () {

    // Fiche du restaurant
    Route::get('/restaurant', [RestaurantController::class, 'show']);
    Route::put('/restaurant', [RestaurantController::class, 'update']);

    // Paramètres fiscaux du restaurant
    Route::get('/restaurant/settings', [RestaurantSettingsController::class, 'show']);
    Route::patch('/restaurant/settings', [RestaurantSettingsController::class, 'update']);
    Route::get('/restaurant/billing', [RestaurantSettingsController::class, 'billing']);

    // Dashboard (admin et gérant)
    Route::get('/dashboard', [DashboardController::class, 'index']);

    // Tables
    Route::get('/tables', [TableController::class, 'index']);
    // Layout des tables (avant la route {table})
    Route::get('/tables/layout', [TableController::class, 'layout']);
    Route::put('/tables/layout', [TableController::class, 'updateLayout']);
        Route::post('/tables/spaces', [TableController::class, 'createSpace']);
            Route::put('/tables/spaces/config', [TableController::class, 'configureSpace']);
    Route::patch('/tables/{table}/rotate', [TableController::class, 'rotate']);
    Route::patch('/tables/{table}/model', [TableController::class, 'updateModel']);
    Route::get('/tables/{table}', [TableController::class, 'show']);
    Route::post('/tables', [TableController::class, 'store']);
    Route::put('/tables/{table}', [TableController::class, 'update']);
    Route::delete('/tables/{table}', [TableController::class, 'destroy']);
    Route::patch('/tables/{table}/status', [TableController::class, 'updateStatus']);

    // Catégories
    Route::post('/categories', [CategoryController::class, 'store']);
    Route::put('/categories/{category}', [CategoryController::class, 'update']);
    Route::delete('/categories/{category}', [CategoryController::class, 'destroy']);

    // Espaces du menu (création : admin et gérant)
    Route::get('/menu-spaces', [\App\Http\Controllers\Api\MenuSpaceController::class, 'index']);
    Route::post('/menu-spaces', [\App\Http\Controllers\Api\MenuSpaceController::class, 'store']);

    // Menu
    Route::get('/menu', [MenuController::class, 'index']);
    Route::get('/menu/{item}', [MenuController::class, 'show']);
    Route::post('/menu', [MenuController::class, 'store']);
    Route::match(['put', 'patch'], '/menu/{item}', [MenuController::class, 'update']);
    Route::delete('/menu/{item}', [MenuController::class, 'destroy']);
    Route::patch('/menu/{item}/availability', [MenuController::class, 'toggleAvailability']);
    Route::patch('/menu/{item}/out-of-stock', [MenuController::class, 'markOutOfStock']);
    Route::patch('/menu/{item}/in-stock', [MenuController::class, 'markInStock']);

    // Suppléments partagés
    Route::get('/supplements', [SupplementController::class, 'index']);
    Route::post('/supplements', [SupplementController::class, 'store']);
    Route::delete('/supplements/{supplement}', [SupplementController::class, 'destroy']);

    // Stock (administrateur et gérant)
    Route::get('/stock/ingredients', [StockIngredientController::class, 'index']);
    Route::post('/stock/ingredients', [StockIngredientController::class, 'store']);
    Route::match(['put', 'patch'], '/stock/ingredients/{ingredient}', [StockIngredientController::class, 'update']);
    Route::delete('/stock/ingredients/{ingredient}', [StockIngredientController::class, 'destroy']);
     Route::get('/stock/recipes', [StockRecipeController::class, 'index']);
    Route::put('/stock/recipes/{item}', [StockRecipeController::class, 'update']);
        Route::post('/stock/ingredients/{ingredient}/restock', [StockMovementController::class, 'restock']);
    Route::post('/stock/ingredients/{ingredient}/adjust', [StockMovementController::class, 'adjust']);
    Route::get('/stock/movements', [StockMovementController::class, 'index']);
    Route::get('/stock/alerts', [StockAlertController::class, 'index']);
    Route::post('/stock/alerts/read-all', [StockAlertController::class, 'readAll']);
    Route::patch('/stock/alerts/{alert}/read', [StockAlertController::class, 'markRead']);

    // Orders
    Route::get('/orders', [OrderController::class, 'index']);
    Route::get('/orders/{order}', [OrderController::class, 'show']);
    Route::post('/orders', [OrderController::class, 'store']);
    Route::post('/orders/{order}/items', [OrderController::class, 'addItem']);
    Route::delete('/orders/{order}/items/{item}', [OrderController::class, 'removeItem']);
    Route::post('/orders/{order}/confirm', [OrderController::class, 'confirm']);
    Route::post('/orders/{order}/cancel', [OrderController::class, 'cancel']);
    Route::post('/orders/{order}/send-to-kitchen', [OrderController::class, 'sendToKitchen']);
    Route::patch('/orders/{order}/status', [OrderController::class, 'updateStatus']);
    // Facture
    Route::get('/orders/{order}/receipt', [ReceiptController::class, 'show']);
    Route::get('/orders/{order}/receipt.pdf', [ReceiptController::class, 'pdf']);

    // Kitchen
    Route::get('/kitchen/pending', [KitchenController::class, 'pendingOrders']);
    Route::patch('/kitchen/orders/{order}/cooking', [KitchenController::class, 'startOrderCooking']);
    Route::patch('/kitchen/orders/{order}/ready', [KitchenController::class, 'markOrderReady']);
    Route::post('/kitchen/orders/{order}/call-waiter', [KitchenController::class, 'callWaiter']);
    Route::patch('/kitchen/items/{item}/rupture', [KitchenController::class, 'markOutOfStock']);

    // Payments
    Route::post('/orders/{order}/payments', [PaymentController::class, 'store']);
    Route::get('/orders/{order}/payments', [PaymentController::class, 'index']);

    // Caisses (CRUD)
    Route::get('/cash/registers', [CashRegisterController::class, 'index']);
    Route::post('/cash/registers', [CashRegisterController::class, 'store']);
    Route::patch('/cash/registers/{register}', [CashRegisterController::class, 'update']);
    Route::delete('/cash/registers/{register}', [CashRegisterController::class, 'destroy']);
        Route::get('/cash/registers/{register}/sessions', [CashRegisterController::class, 'sessions']);

    // Caisse — sessions
    Route::post('/cash/sessions/open', [CashSessionController::class, 'open']);
    Route::post('/cash/sessions/{session}/close', [CashSessionController::class, 'close']);
    Route::post('/cash/sessions/{session}/movements', [CashSessionController::class, 'addMovement']);
    Route::get('/cash/sessions/{session}/movements', [CashSessionController::class, 'listMovements']);
    Route::get('/cash/sessions/{session}', [CashSessionController::class, 'show']);
    Route::get('/cash/sessions/{session}/report', [CashSessionController::class, 'report']);
    Route::get('/cash/sessions/{session}/report.pdf', [CashSessionController::class, 'reportPdf']);

    // Caisse — résumé et historique
    Route::get('/cash/summary', [CashController::class, 'summary']);
    Route::get('/payments', [PaymentsHistoryController::class, 'index']);

    // Numéros Mobile Money du restaurant
    Route::get('/payment-numbers', [PaymentNumberController::class, 'index']);
    Route::post('/payment-numbers', [PaymentNumberController::class, 'store']);
    Route::patch('/payment-numbers/{paymentNumber}', [PaymentNumberController::class, 'update']);
    Route::delete('/payment-numbers/{paymentNumber}', [PaymentNumberController::class, 'destroy']);

    // Demandes d'encaissement
    Route::get('/collection-requests', [CollectionRequestController::class, 'index']);
    Route::get('/collection-requests/{collectionRequest}', [CollectionRequestController::class, 'show']);
    Route::post('/collection-requests', [CollectionRequestController::class, 'store']);
    Route::post('/collection-requests/{collectionRequest}/validate', [CollectionRequestController::class, 'validateCollection']);
    Route::delete('/collection-requests/{collectionRequest}', [CollectionRequestController::class, 'cancel']);

    // Stats sidebar
    Route::get('/stats', [StatsController::class, 'index']);
    Route::get('/stats/z-report/closed', [StatsController::class, 'closedList']);
    Route::get('/stats/z-report/closed/{id}', [StatsController::class, 'closedShow']);
        Route::get('/stats/z-report/pdf', [StatsController::class, 'zReportPdf']);
    Route::get('/stats/z-report', [StatsController::class, 'zReport']);
    Route::post('/stats/z-report/close', [StatsController::class, 'close']);

    // Logs (admin only)
    Route::get('/logs', [LogController::class, 'index']);

    // Users (admin only)
    Route::get('/users', [UserController::class, 'index']);
    Route::post('/users', [UserController::class, 'store']);
    Route::put('/users/{user}', [UserController::class, 'update']);
    Route::delete('/users/{user}', [UserController::class, 'destroy']);
});

// Route de test
Route::get('/test', function () {
    return response()->json(['message' => 'API works!']);
});
