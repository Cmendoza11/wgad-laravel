<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The guided tours: remembering which ones a user finished or skipped, and starting them over (Settings → Walkthrough).
 */
class WalkthroughController extends Controller
{
    /** Every tour there is; each role sees its own (frontend/src/lib/tours.ts). */
    public const TOURS = ['proponent', 'scorer', 'scorer-inbox', 'scoring-page', 'admin'];

    /**
     * POST /api/v1/walkthrough/{tour}/complete: finished or skipped, so it does not start by itself again.
     */
    public function complete(Request $request, string $tour): JsonResponse
    {
        abort_unless(in_array($tour, self::TOURS, true), 404);

        $user = $request->user();
        $done = array_values(array_unique([...($user->walkthrough_completed ?? []), $tour]));
        $user->forceFill(['walkthrough_completed' => $done])->save();

        return response()->json(['completed' => $done]);
    }

    /**
     * DELETE /api/v1/walkthrough: show every tour again (or only ?tour=…), from the start.
     */
    public function reset(Request $request): JsonResponse
    {
        $validated = $request->validate(['tour' => ['nullable', Rule::in(self::TOURS)]]);

        $user = $request->user();
        $done = isset($validated['tour'])
            ? array_values(array_diff($user->walkthrough_completed ?? [], [$validated['tour']]))
            : [];
        $user->forceFill(['walkthrough_completed' => $done])->save();

        return response()->json(['message' => 'The walkthrough will show again.', 'completed' => $done]);
    }
}
