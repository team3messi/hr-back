<?php

declare(strict_types=1);

namespace Modules\Identity\Actions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Enums\PasswordResetRequestStatus;
use Modules\Identity\Models\PasswordResetRequest;
use Modules\Identity\Models\User;

/** H-01: the requester withdraws a pending reset request. */
final class CancelPasswordResetRequest
{
    public function handle(PasswordResetRequest $request, User $requester): PasswordResetRequest
    {
        return DB::transaction(function () use ($request, $requester): PasswordResetRequest {
            $locked = PasswordResetRequest::query()->lockForUpdate()->findOrFail($request->id);

            if ($locked->requested_by_user_id !== $requester->id) {
                throw new AuthorizationException;
            }

            if ($locked->status !== PasswordResetRequestStatus::Pending) {
                throw ValidationException::withMessages(['request' => __('identity.reset_request_not_pending')]);
            }

            $locked->update(['status' => PasswordResetRequestStatus::Cancelled]);

            return $locked;
        });
    }
}
