<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Controllers;

use Dedoc\Scramble\Attributes\BodyParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Identity\Actions\CancelPasswordResetRequest;
use Modules\Identity\Actions\DecidePasswordResetRequest;
use Modules\Identity\Actions\ListPasswordResetRequests;
use Modules\Identity\Http\Requests\ListPasswordResetRequestsRequest;
use Modules\Identity\Http\Requests\PasswordResetRequestActionRequest;
use Modules\Identity\Http\Resources\PasswordResetRequestResource;
use Modules\Identity\Models\PasswordResetRequest;
use Modules\Identity\Models\User;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** H-01: password resets for accounts WITHOUT an email need the CEO or the Deputy CEO (two people). */
final class PasswordResetRequestController
{
    /**
     * List password-reset requests, newest first.
     *
     * The CEO and the Deputy CEO see every request; anyone else only the requests they submitted. Never a request
     * about the viewer's own account.
     */
    public function index(ListPasswordResetRequestsRequest $request, ListPasswordResetRequests $action): AnonymousResourceCollection
    {
        return PasswordResetRequestResource::collection($action->handle($this->actor($request), $request->status(), $request->perPage()));
    }

    /**
     * Approve a reset: returns the one-time password ONCE, to the approver only.
     *
     * An active CEO or Deputy CEO, never the requester nor the account itself (V7 for sensitive accounts). The
     * account must change it at first login; its sessions are revoked; its holder and the other seat are told.
     */
    public function approve(PasswordResetRequestActionRequest $request, PasswordResetRequest $passwordResetRequest, DecidePasswordResetRequest $action): JsonResponse
    {
        $note = $request->input('note');
        $result = $action->handle($passwordResetRequest, $this->actor($request), true, is_string($note) ? $note : null);

        return response()->json(['data' => [
            'request' => new PasswordResetRequestResource($result['request']->load(['user', 'requestedBy'])),
            /**
             * Shown ONCE: never stored readable, never shown to the requester. Null for a first-email request (G-44):
             * approving it mails a confirmation link to the new address instead of issuing a password.
             *
             * @var string|null
             */
            'temporary_password' => $result['temporary_password'],
        ]])->header('Cache-Control', 'no-store'); // owner (c): never cached on the way
    }

    /** Reject a reset request (`note` required). Same deciders as approve. */
    #[BodyParameter('note', 'Why the request is rejected (shown to the requester).', required: true, type: 'string')]
    public function reject(PasswordResetRequestActionRequest $request, PasswordResetRequest $passwordResetRequest, DecidePasswordResetRequest $action): PasswordResetRequestResource
    {
        $result = $action->handle($passwordResetRequest, $this->actor($request), false, $request->string('note')->toString());

        return new PasswordResetRequestResource($result['request']->load(['user', 'requestedBy']));
    }

    /** Withdraw a pending reset request: only the requester. */
    public function cancel(PasswordResetRequestActionRequest $request, PasswordResetRequest $passwordResetRequest, CancelPasswordResetRequest $action): PasswordResetRequestResource
    {
        return new PasswordResetRequestResource($action->handle($passwordResetRequest, $this->actor($request))->load(['user', 'requestedBy']));
    }

    private function actor(ListPasswordResetRequestsRequest|PasswordResetRequestActionRequest $request): User
    {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new AccessDeniedHttpException;
        }

        return $user;
    }
}
