<?php

declare(strict_types=1);

namespace Modules\Notifications\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Identity\Models\User;
use Modules\Notifications\Actions\DeletePushSubscription;
use Modules\Notifications\Actions\SavePushSubscription;
use Modules\Notifications\Http\Requests\PushSubscriptionRequest;
use Modules\Notifications\Push\PushSender;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * @tags Notifications
 */
final class PushSubscriptionController
{
    /**
     * Web Push public key.
     *
     * The VAPID public key the browser needs for `pushManager.subscribe({applicationServerKey})`. `enabled` is false
     * (and the key null) while push is not configured on the server.
     *
     * @response array{enabled: bool, public_key: string|null}
     */
    public function vapidPublicKey(PushSender $sender): JsonResponse
    {
        $key = config('hr.push.vapid_public_key');

        return response()->json([
            'enabled' => $sender->isConfigured(),
            'public_key' => $sender->isConfigured() && is_string($key) ? $key : null,
        ]);
    }

    /**
     * Subscribe this browser to push.
     *
     * Send the browser's `PushSubscription.toJSON()`. Idempotent; an endpoint already registered moves to the
     * current user.
     */
    public function store(PushSubscriptionRequest $request, SavePushSubscription $action): Response
    {
        $userAgent = $request->userAgent();
        $action->handle($this->user($request), $request->endpoint(), $request->key('p256dh'), $request->key('auth'), $userAgent === null ? null : mb_substr($userAgent, 0, 1000));

        return response()->noContent();
    }

    /**
     * Unsubscribe this browser.
     *
     * Call on logout or when the user turns push off. Only the user's own subscription is removed.
     */
    public function destroy(PushSubscriptionRequest $request, DeletePushSubscription $action): Response
    {
        $action->handle($this->user($request), $request->endpoint());

        return response()->noContent();
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new AccessDeniedHttpException;
        }

        return $user;
    }
}
