<?php

namespace App\Http\Controllers\Auth;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\RegisterUserRequest;
use Illuminate\Http\JsonResponse;

class RegisteredUserController extends Controller
{
    /**
     * Roles a visitor may pick on the registration form.
     */
    public function create(): JsonResponse
    {
        return response()->json([
            'roles' => collect(Role::registrable())->map(fn (Role $r) => ['value' => $r->value, 'label' => $r->label()]),
        ]);
    }

    /**
     * New accounts start inactive and wait for an administrator's approval (RegisterUserRequest::register).
     */
    public function store(RegisterUserRequest $request): JsonResponse
    {
        $request->register();

        return response()->json([
            'message' => 'Registration submitted. Once an administrator approves your account, a one-time password is e-mailed to you.',
        ], 201);
    }
}
