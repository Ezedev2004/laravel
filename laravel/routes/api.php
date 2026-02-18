<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ArticleController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\SearchController;

// ─── PUBLIC ROUTES ───────────────────────────────────────────────────────────
Route::post('/register', [AuthController::class, 'register']);
Route::post('/login',    [AuthController::class, 'login']);

// Public article listing & search
Route::get('/articles',            [ArticleController::class, 'index']);
Route::get('/articles/{article}',  [ArticleController::class, 'show']);
Route::post('/search/text',        [SearchController::class, 'searchByText']);
Route::post('/search/voice',       [SearchController::class, 'searchByVoice']);
Route::post('/search/image',       [SearchController::class, 'searchByImage']);

// ─── AUTHENTICATED USER ROUTES ────────────────────────────────────────────────
Route::middleware(['auth:sanctum', 'throttle:60,1'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me',      [AuthController::class, 'me']);
    Route::put('/me',      [AuthController::class, 'updateProfile']);

    // Orders & Payments
    Route::post('/payments/initiate', [PaymentController::class, 'initiate']);
    Route::post('/payments/callback', [PaymentController::class, 'callback']);
    Route::get('/orders',             [PaymentController::class, 'userOrders']);
    Route::get('/orders/{order}',     [PaymentController::class, 'showOrder']);
});

// ─── ADMIN ROUTES ─────────────────────────────────────────────────────────────
Route::middleware(['auth:sanctum', 'role:admin', 'throttle:120,1'])->prefix('admin')->group(function () {
    // Articles CRUD
    Route::apiResource('articles', ArticleController::class)->except(['index', 'show']);

    // Users CRUD
    Route::apiResource('users', UserController::class);
    Route::patch('/users/{user}/toggle-status', [UserController::class, 'toggleStatus']);

    // Dashboard stats
    Route::get('/stats', [UserController::class, 'stats']);
});