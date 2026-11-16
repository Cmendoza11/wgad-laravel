<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Auth\GoogleSignInController;
use App\Services\Gad\Ai\AiScoringService;
use App\Support\Settings;
use Illuminate\Http\JsonResponse;

class AppInfoController extends Controller
{
    /**
     * Public branding for the login page, the app shell and printouts (edited under Admin → Settings),
     * and whether the AI runs on the university's own machine (for the data privacy notice).
     */
    public function __invoke(AiScoringService $ai): JsonResponse
    {
        return response()->json([
            'institution' => Settings::get('institution_name'),
            'campus' => Settings::get('campus_name'),
            'office' => Settings::get('office_name'),
            'aiLocal' => $ai->runsLocally(),
            'aiProvider' => $ai->providerName(),
            // Show "Continue with Google" only once GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET are set.
            'googleLogin' => GoogleSignInController::configured(),
        ]);
    }
}
