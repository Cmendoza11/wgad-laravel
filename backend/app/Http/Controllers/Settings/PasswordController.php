<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Rules\NotRecentlyUsedPassword;
use App\Support\Audit;
use App\Support\OneTimePassword;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

class PasswordController extends Controller
{
    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', Password::defaults(), 'confirmed', new NotRecentlyUsedPassword($request->user())],
        ]);

        $request->user()->forceFill([
            'password' => Hash::make($validated['password']),
            ...OneTimePassword::cleared(),
        ])->save();

        // Other sessions of this account are signed out on their next request (Sanctum's AuthenticateSession).
        Audit::log('password_changed');

        return response()->json(['message' => 'Password updated.']);
    }
}
