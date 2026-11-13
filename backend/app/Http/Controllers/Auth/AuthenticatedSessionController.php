<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

class AuthenticatedSessionController extends Controller
{
    /**
     * The signed-in user and their latest notifications (the frontend's session bootstrap).
     */
    public function show(Request $request): JsonResponse
    {
        return response()->json(self::payload($request->user()));
    }

    public function store(LoginRequest $request): JsonResponse
    {
        $request->authenticate();

        $request->session()->regenerate();

        $request->user()->forceFill(['last_login_at' => now()])->save();
        Audit::log('user_login', 'Successful login');

        return response()->json(self::payload($request->user()));
    }

    public function destroy(Request $request): Response
    {
        Audit::log('user_logout');
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }

    /**
     * @return array{user: User, notifications: array{unread: int, items: mixed}}
     */
    public static function payload(User $user): array
    {
        return [
            'user' => $user,
            'notifications' => [
                'unread' => $user->unreadNotifications()->count(),
                'items' => $user->notifications()->latest()->limit(8)->get()->map(fn ($n) => [
                    'id' => $n->id,
                    'title' => $n->data['title'] ?? '',
                    'message' => $n->data['message'] ?? '',
                    'url' => $n->data['url'] ?? null,
                    'read' => $n->read_at !== null,
                    'created_at' => $n->created_at?->toIso8601String(),
                ]),
            ],
        ];
    }
}
