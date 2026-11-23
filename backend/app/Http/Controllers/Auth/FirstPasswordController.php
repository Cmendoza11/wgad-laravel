<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Rules\NotRecentlyUsedPassword;
use App\Support\Audit;
use App\Support\OneTimePassword;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

/**
 * PUT /api/v1/password/first: right after signing in with the one-time password, the user chooses their own.
 * The current password is not asked again: the user has just entered it.
 */
class FirstPasswordController extends Controller
{
    public function update(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->must_change_password, 403, 'Your password is already set. Change it under Settings → Password.');

        $validated = $request->validate([
            // NotRecentlyUsedPassword also refuses the one-time password itself (the current password).
            'password' => ['required', Password::defaults(), 'confirmed', new NotRecentlyUsedPassword($user)],
        ]);

        $user->forceFill(['password' => Hash::make($validated['password']), ...OneTimePassword::cleared()])->save();
        Audit::log('password_set', 'Replaced the one-time password with their own');

        return response()->json(['message' => 'Your password is set. Welcome!', 'user' => $user]);
    }
}
