<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;

/**
 * The notification center (issue #163, docs/notifications.md): the
 * authenticated user's own rows in Laravel's `notifications` table —
 * listed, counted, marked read. Ownership is enforced by scoping every
 * query to the user's own `notifications()` relation, so another user's
 * row is a 404, never a leak. No pagination and no delete in v1: the
 * center shows the latest rows and marks them read; both can be added on
 * top without a contract break.
 */
class NotificationController extends Controller
{
    /** How many of the latest notifications the center lists. */
    private const LIST_LIMIT = 20;

    /**
     * The latest notifications, newest first — mapped explicitly so the
     * payload is the center's contract, not the model's internals (the
     * `notifiable` morph columns stay server-side). The created_at tie
     * breaks by id, so the order is deterministic despite the UUID primary
     * key.
     */
    public function index(Request $request): JsonResponse
    {
        $notifications = $this->currentUser($request)
            ->notifications()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::LIST_LIMIT)
            ->get()
            ->map(fn (DatabaseNotification $notification): array => $this->present($notification))
            ->all();

        return response()->json(['notifications' => $notifications]);
    }

    /** The unread badge count — what the top-bar bell shows. */
    public function unreadCount(Request $request): JsonResponse
    {
        return response()->json([
            'count' => $this->currentUser($request)->notifications()->whereNull('read_at')->count(),
        ]);
    }

    /**
     * Mark one notification read — 404 when it is not the user's own row
     * (the scoped query never sees another user's notifications).
     */
    public function read(Request $request, string $notification): JsonResponse
    {
        $row = $this->currentUser($request)
            ->notifications()
            ->whereKey($notification)
            ->firstOrFail();

        $row->markAsRead();

        return response()->json(['notification' => $this->present($row)]);
    }

    /** Mark every unread notification read; answers how many were marked. */
    public function readAll(Request $request): JsonResponse
    {
        $count = $this->currentUser($request)
            ->notifications()
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json(['count' => $count]);
    }

    /**
     * The center's row shape: the payload as stored, the read state, and
     * the timestamps in the API's ISO convention. `read_at` is nullable
     * (the unread rows); `created_at` never is — the column is NOT NULL
     * and every writer goes through Eloquent, which always sets it. The
     * TS type (`NotificationRow`) carries the same contract.
     *
     * @return array<string, mixed>
     */
    private function present(DatabaseNotification $notification): array
    {
        return [
            'id' => $notification->id,
            'data' => $notification->data,
            'read_at' => $notification->read_at?->toISOString(),
            'created_at' => $notification->created_at->toISOString(),
        ];
    }
}
