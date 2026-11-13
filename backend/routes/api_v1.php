<?php

use App\Http\Controllers\Api\V1\ProposalController;
use Illuminate\Support\Facades\Route;

/*
| Version 1 of the public REST API. Every URL here starts with /api/v1 (registered in bootstrap/app.php), so a future
| /api/v2 can change the data contract without breaking clients that still call v1.
*/

Route::middleware('auth:sanctum')->group(function () {
    Route::apiResource('proposals', ProposalController::class)->only(['index']);
});
