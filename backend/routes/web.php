<?php

use App\Http\Controllers\Auth\GoogleSignInController;
use App\Http\Controllers\SpaController;
use Illuminate\Support\Facades\Route;

/*
| The API lives in routes/api.php. Every other path belongs to the React app (../frontend): Laravel serves its
| production build (public/spa) when it exists, otherwise it sends the browser to the Vite dev server.
*/
Route::get('/', SpaController::class)->middleware('throttle:pages')->name('home');

// Sign in with Google: browser redirects, so these are web routes (session, cookies), not JSON API routes.
Route::middleware('throttle:login')->prefix('auth/google')->name('google.')->group(function () {
    Route::get('redirect', [GoogleSignInController::class, 'redirect'])->name('redirect');
    Route::get('callback', [GoogleSignInController::class, 'callback'])->name('callback');
});

Route::fallback(SpaController::class)->middleware('throttle:pages')->where('fallbackPlaceholder', '(?!api/|sanctum/).*');
