<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Gad\Ai\AiScoringService;
use App\Support\Audit;
use App\Support\OneTimePassword;
use App\Support\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SettingController extends Controller
{
    public function index(AiScoringService $ai): JsonResponse
    {
        return response()->json([
            'settings' => Settings::all(),
            // Whether the server allows AI scoring at all (WGAD_AI_ENABLED plus an API key or a local model).
            'aiAvailable' => $ai->isAvailable(),
            'aiLocal' => $ai->runsLocally(),
            'aiProvider' => $ai->providerName(),
            'activeScorers' => User::activeScorers()->count(),
            'scorers' => User::activeScorers()->orderBy('name')->get(['id', 'name', 'email']),
            // Two-factor codes need real e-mail; "log" and "array" only write them to the log or memory.
            'mailDelivers' => OneTimePassword::mailDelivers(),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $changed = Settings::put($request->validate(Settings::rules()), $request->user()->id);

        if ($changed !== []) {
            Audit::log('settings_updated', 'Changed '.implode(', ', $changed));
        }

        return response()->json([
            'message' => $changed !== [] ? 'Settings saved.' : 'Nothing changed.',
            'settings' => Settings::all(),
        ]);
    }
}
