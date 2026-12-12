<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CategoryApiController;
use App\Http\Controllers\Api\ProductApiController;
use App\Http\Controllers\Api\StaffApiController;
use App\Http\Controllers\Api\StockMovementApiController;
use App\Support\TokenAbilities as Can;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API routes  (all paths are prefixed with /api)
|--------------------------------------------------------------------------
|
| Every protected request needs:   Authorization: Bearer <token>
|                                  Accept: application/json
|
| A request must pass three independent checks:
|   1. auth:sanctum   - the token exists, is not expired and belongs to a user
|   2. abilities:...  - this token was issued with the ability the route needs
|   3. policy         - the user's role allows the action (checked in the controller)
|
*/

// --- Public: exchange e-mail + password for a token (strictly rate limited) -------------
Route::middleware('throttle:api-login')->group(function () {
    Route::post('/login', [AuthController::class, 'issueToken']);
    Route::post('/sanctum/token', [AuthController::class, 'issueToken']); // alias of /login
});

// --- Protected ----------------------------------------------------------------------------
Route::middleware(['auth:sanctum', 'api.token', 'api.active', 'throttle:api'])->group(function () {

    // Any valid token
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'revokeToken']);          // this token only
    Route::post('/logout-all', [AuthController::class, 'revokeAllTokens']);  // every token of the user
    Route::get('/tokens', [AuthController::class, 'listTokens']);
    Route::delete('/tokens/{tokenId}', [AuthController::class, 'destroyToken'])->whereNumber('tokenId');

    // Read inventory
    Route::middleware('abilities:' . Can::READ)->group(function () {
        Route::get('/products', [ProductApiController::class, 'index']);
        Route::get('/products/{product}', [ProductApiController::class, 'show']);
        Route::get('/low-stock', [ProductApiController::class, 'lowStock']);
        Route::get('/categories', [CategoryApiController::class, 'index']);
        Route::get('/categories/{category}', [CategoryApiController::class, 'show']);
        Route::get('/stock-movements', [StockMovementApiController::class, 'index']);
    });

    // Record stock in / out
    Route::post('/stock-movements', [StockMovementApiController::class, 'store'])
        ->middleware('abilities:' . Can::WRITE);

    // Change the catalogue (owner tokens only)
    Route::middleware('abilities:' . Can::CATALOG)->group(function () {
        Route::post('/products', [ProductApiController::class, 'store']);
        Route::put('/products/{product}', [ProductApiController::class, 'update']);
        Route::delete('/products/{product}', [ProductApiController::class, 'destroy']);

        Route::post('/categories', [CategoryApiController::class, 'store']);
        Route::put('/categories/{category}', [CategoryApiController::class, 'update']);
        Route::delete('/categories/{category}', [CategoryApiController::class, 'destroy']);
    });

    // Staff administration (owner tokens only)
    Route::middleware('abilities:' . Can::STAFF)->group(function () {
        Route::get('/staff', [StaffApiController::class, 'index']);
        Route::post('/staff', [StaffApiController::class, 'store']);
        Route::delete('/staff/{user}', [StaffApiController::class, 'destroy']);
    });
});
