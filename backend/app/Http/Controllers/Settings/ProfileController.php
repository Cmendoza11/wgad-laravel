<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;

class ProfileController extends Controller
{
    public function update(ProfileUpdateRequest $request): JsonResponse
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        $changed = array_keys(collect($request->user()->getChanges())->except(['updated_at', 'email_verified_at'])->all());
        if ($changed !== []) {
            Audit::log('profile_updated', 'Changed '.implode(', ', $changed));
        }

        return response()->json(['message' => 'Profile saved.', 'user' => $request->user()]);
    }
}
