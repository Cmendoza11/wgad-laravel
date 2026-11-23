<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;

class NotificationController extends Controller
{
    /**
     * Mark one notification read and tell the frontend where it points.
     */
    public function read(Request $request, string $id): JsonResponse
    {
        $notification = $request->user()->notifications()->findOrFail($id);
        $notification->markAsRead();

        return response()->json(['url' => $notification->data['url'] ?? null]);
    }

    public function readAll(Request $request): JsonResponse
    {
        $request->user()->unreadNotifications->markAsRead();

        return response()->json(['message' => null]);
    }

    /**
     * POST /api/v1/notifications/read-path: the user opened a page, so the unread notifications that link to exactly that
     * page are seen (the sidebar badge for it goes away).
     */
    public function readPath(Request $request): JsonResponse
    {
        $path = self::pathOf($request->validate(['path' => ['required', 'string', 'max:255']])['path']);

        $request->user()->unreadNotifications
            ->filter(fn (DatabaseNotification $n) => self::pathOf($n->data['url'] ?? null) === $path)
            ->each(fn (DatabaseNotification $n) => $n->markAsRead());

        return response()->json(['by_path' => self::unreadByPath($request->user())]);
    }

    /**
     * How many unread notifications link to each page, by path ("/admin/users?status=pending" counts as "/admin/users").
     *
     * @return array<string, int>
     */
    public static function unreadByPath(User $user): array
    {
        return $user->unreadNotifications()->get(['data'])
            ->map(fn (DatabaseNotification $n) => self::pathOf($n->data['url'] ?? null))
            ->filter()
            ->countBy()
            ->all();
    }

    /**
     * The path of a link, without host, query or trailing slash; null when it has none.
     */
    private static function pathOf(?string $url): ?string
    {
        if ($url === null || $url === '') {
            return null;
        }
        $path = '/'.trim((string) parse_url($url, PHP_URL_PATH), '/');

        return $path === '/' ? '/' : rtrim($path, '/');
    }
}
