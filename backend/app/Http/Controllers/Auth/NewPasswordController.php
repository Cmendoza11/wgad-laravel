<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Rules\NotRecentlyUsedPassword;
use App\Support\Audit;
use App\Support\OneTimePassword;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;

class NewPasswordController extends Controller
{
    /**
     * Set a new password using the token from the reset e-mail (the link opens the frontend's reset page).
     */
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'token' => 'required',
            'email' => 'required|email',
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
        ]);

        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function ($user) use ($request) {
                // The account is only known once the token checks out; a rejected password keeps the token usable.
                Validator::make($request->only('password'), [
                    'password' => [new NotRecentlyUsedPassword($user)],
                ])->validate();

                $user->forceFill([
                    'password' => Hash::make($request->password),
                    'remember_token' => Str::random(60),
                    ...OneTimePassword::cleared(),
                ])->save();

                event(new PasswordReset($user));
                Audit::log('password_reset', 'Password reset with the e-mailed link', userId: $user->id);
            }
        );

        if ($status == Password::PasswordReset) {
            return response()->json(['message' => __($status)]);
        }

        throw ValidationException::withMessages([
            'email' => [__($status)],
        ]);
    }
}
