<?php

use App\Http\Controllers\SpaController;
use Illuminate\Support\Facades\Route;

/*
| The API lives in routes/api.php. Every other path belongs to the React app (../frontend): Laravel serves its
| production build (public/spa) when it exists, otherwise it sends the browser to the Vite dev server.
*/
Route::get('/', SpaController::class)->name('home');

Route::fallback(SpaController::class)->where('fallbackPlaceholder', '(?!api/|sanctum/).*');
