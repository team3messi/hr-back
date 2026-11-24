<?php

declare(strict_types=1);

namespace Modules\Notifications\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Identity\Models\User;
use Modules\Notifications\Actions\CountUnreadNotifications;
use Modules\Notifications\Actions\ListNotifications;
use Modules\Notifications\Actions\MarkAllNotificationsRead;
use Modules\Notifications\Actions\MarkNotificationRead;
use Modules\Notifications\Http\Requests\ListNotificationsRequest;
use Modules\Notifications\Http\Resources\NotificationResource;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @tags Notifications
 */
final class NotificationController
{
    /**
     * List my notifications.
     *
     * Newest first, paginated; `unread=1` for unread only. Texts are in my language.
     */
    public function index(ListNotificationsRequest $request, ListNotifications $action): AnonymousResourceCollection
    {
        return NotificationResource::collection($action->handle($this->user($request), $request->unreadOnly(), $request->perPage()));
    }

    /**
     * Count my unread notifications.
     *
     * @response array{data: array{unread: int}}
     */
    public function unreadCount(Request $request, CountUnreadNotifications $action): JsonResponse
    {
        return response()->json(['data' => ['unread' => $action->handle($this->user($request))]]);
    }

    /**
     * Mark one of my notifications as read.
     *
     * 404 for a notification that is not mine.
     *
     * @throws NotFoundHttpException
     */
    public function markRead(Request $request, string $notification, MarkNotificationRead $action): NotificationResource
    {
        return new NotificationResource($action->handle($this->user($request), $notification));
    }

    /**
     * Mark all my notifications as read.
     *
     * @response array{data: array{marked: int}}
     */
    public function markAllRead(Request $request, MarkAllNotificationsRead $action): JsonResponse
    {
        return response()->json(['data' => ['marked' => $action->handle($this->user($request))]]);
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User, 401);

        return $user;
    }
}
