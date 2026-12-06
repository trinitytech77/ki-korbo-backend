<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\DocumentController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\ServiceCategoryController;
use App\Http\Controllers\Api\V1\ServiceController;
use App\Http\Controllers\Api\V1\TaskController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes - V1
|--------------------------------------------------------------------------
*/

Route::prefix('v1')->group(function () {

    // ==========================================
    // 1. Authentication Routes
    // ==========================================
    Route::prefix('auth')->group(function () {
        Route::post('/register',        [AuthController::class, 'register'])->name('auth.register');
        Route::post('/register/agent',  [AuthController::class, 'registerAgent'])->name('auth.register.agent'); // ← Join as Agent
        Route::post('/login',           [AuthController::class, 'login'])->name('auth.login');
        Route::post('/otp/verify',      [AuthController::class, 'verifyOtp'])->name('auth.otp.verify');
        Route::post('/verify-otp',      [AuthController::class, 'verifyOtp'])->name('auth.verify-otp');

        // Protected Auth Routes
        Route::middleware('auth:sanctum')->group(function () {
            Route::post('/logout', [AuthController::class, 'logout'])->name('auth.logout');
            Route::get('/me',      [ProfileController::class, 'show'])->name('auth.me');
        });
    });

    // ==========================================
    // 2. Protected User Profile & RBAC Routes
    // ==========================================
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/me', [ProfileController::class, 'show'])->name('me');
        Route::put('/me', [ProfileController::class, 'update'])->name('me.update');

        Route::get('/profile', [ProfileController::class, 'show'])->name('profile.show');
        Route::put('/profile', [ProfileController::class, 'update'])->name('profile.update');
    });

    // ==========================================
    // 3. Service Engine Routes (Day 6)
    // ==========================================

    // Public Service & Category Discovery Endpoints
    Route::get('/services', [ServiceController::class, 'index'])->name('services.index');
    Route::get('/services/{service}', [ServiceController::class, 'show'])->name('services.show');
    Route::get('/service-categories', [ServiceCategoryController::class, 'index'])->name('service-categories.index');
    Route::get('/service-categories/{category}', [ServiceCategoryController::class, 'show'])->name('service-categories.show');

    // Admin & Operational Management Endpoints (Protected by Sanctum + Policies)
    Route::middleware('auth:sanctum')->group(function () {
        // Services CRUD
        Route::post('/services', [ServiceController::class, 'store'])->name('services.store');
        Route::put('/services/{service}', [ServiceController::class, 'update'])->name('services.update');
        Route::delete('/services/{service}', [ServiceController::class, 'destroy'])->name('services.destroy');

        // Service Categories CRUD
        Route::post('/service-categories', [ServiceCategoryController::class, 'store'])->name('service-categories.store');
        Route::put('/service-categories/{category}', [ServiceCategoryController::class, 'update'])->name('service-categories.update');
        Route::delete('/service-categories/{category}', [ServiceCategoryController::class, 'destroy'])->name('service-categories.destroy');
    });

    // ==========================================
    // 4. Task Order Lifecycle Routes (Day 7 & 8)
    // ==========================================
    Route::prefix('tasks')->middleware('auth:sanctum')->group(function () {
        Route::get('/',                          [TaskController::class, 'index'])->name('tasks.index');
        Route::post('/',                         [TaskController::class, 'store'])->name('tasks.store');
        Route::get('/{task}',                    [TaskController::class, 'show'])->name('tasks.show');
        Route::post('/{task}/status',            [TaskController::class, 'updateStatus'])->name('tasks.status');
        Route::post('/{task}/assign',            [TaskController::class, 'assignAgent'])->name('tasks.assign');
        Route::post('/{task}/cancel',            [TaskController::class, 'cancel'])->name('tasks.cancel');
        Route::post('/{task}/documents',         [TaskController::class, 'uploadDocument'])->name('tasks.documents.upload');
        Route::get('/{task}/documents',          [TaskController::class, 'documents'])->name('tasks.documents.index');
    });

    // ==========================================
    // 5. Document Vault Routes (Day 11)
    // ==========================================
    // Signed temporary streaming route (HMAC signature & expiry enforced by 'signed' middleware)
    Route::get('/documents/{document}/stream', [DocumentController::class, 'stream'])
        ->middleware('signed')
        ->name('documents.stream');

    Route::prefix('documents')->middleware('auth:sanctum')->group(function () {
        Route::get('/',                      [DocumentController::class, 'index'])->name('documents.index');
        Route::post('/',                     [DocumentController::class, 'store'])->name('documents.store');
        Route::get('/{document}',            [DocumentController::class, 'show'])->name('documents.show');
        Route::get('/{document}/signed-url', [DocumentController::class, 'signedUrl'])->name('documents.signed-url');
        Route::get('/{document}/download',   [DocumentController::class, 'download'])->name('documents.download');
        Route::post('/{document}/verify',    [DocumentController::class, 'verify'])->name('documents.verify');
        Route::get('/{document}/logs',       [DocumentController::class, 'logs'])->name('documents.logs');
        Route::delete('/{document}',         [DocumentController::class, 'destroy'])->name('documents.destroy');
    });

});
