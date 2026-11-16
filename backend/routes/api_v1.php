<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\ProponentsController;
use App\Http\Controllers\Api\V1\ProposalController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\UserProposalsController;
use Illuminate\Support\Facades\Route;

/*
| Version 1 of the public REST API. Every URL here starts with /api/v1 (registered in bootstrap/app.php), so a future
| /api/v2 can change the data contract without breaking clients that still call v1. Clients authenticate with a JWT:
| POST /auth/login returns it, and every protected request sends "Authorization: Bearer <token>".
*/

// Public: no token needed
Route::prefix('auth')->name('auth.')->group(function () {
    Route::post('register', [AuthController::class, 'register'])->middleware('throttle:auth-forms')->name('register');
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login')->name('login');
    Route::post('login/verify', [AuthController::class, 'verifyTwoFactor'])->middleware('throttle:two-factor')->name('login.verify');
});

// Protected: auth:api answers 401 without a valid, unrevoked token; "active" signs out deactivated accounts
// "password.set": an account still on its one-time password may only read itself, refresh or log out
Route::middleware(['auth:api', 'active', 'password.set'])->group(function () {
    Route::prefix('auth')->name('auth.')->withoutMiddleware('password.set')->group(function () {
        Route::get('me', [AuthController::class, 'me'])->name('me');
        Route::post('refresh', [AuthController::class, 'refresh'])->name('refresh');
        Route::post('logout', [AuthController::class, 'logout'])->name('logout');
    });

    // Uploads parse a Word file on every request, so writes share the "uploads" limit with the web app
    Route::apiResource('proposals', ProposalController::class)->only(['index', 'show', 'store', 'destroy'])->middlewareFor('store', 'throttle:uploads');
    // PUT replaces the whole proposal (our own method name: replace); PATCH changes only the fields sent
    Route::put('proposals/{proposal}', [ProposalController::class, 'replace'])->middleware('throttle:uploads')->name('proposals.replace');
    Route::patch('proposals/{proposal}', [ProposalController::class, 'update'])->middleware('throttle:uploads')->name('proposals.update');

    // Proponents are read only: list and show
    Route::apiResource('proponents', ProponentsController::class)->only(['index', 'show']);

    // Account management (administrators): PUT replaces, PATCH updates
    Route::apiResource('users', UserController::class)->except(['update']);
    Route::put('users/{user}', [UserController::class, 'replace'])->name('users.replace');
    Route::patch('users/{user}', [UserController::class, 'update'])->name('users.update');

    // The proposals of one user: /users/{user}/proposals, with the same write operations as /proposals
    Route::apiResource('users.proposals', UserProposalsController::class)->only(['index', 'store', 'destroy'])->middlewareFor('store', 'throttle:uploads');
    Route::put('users/{user}/proposals/{proposal}', [UserProposalsController::class, 'replace'])->middleware('throttle:uploads')->name('users.proposals.replace');
    Route::patch('users/{user}/proposals/{proposal}', [UserProposalsController::class, 'update'])->middleware('throttle:uploads')->name('users.proposals.update');
});
