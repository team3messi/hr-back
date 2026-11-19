<?php

declare(strict_types=1);

namespace Modules\Requests\Actions;

use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Requests\Enums\AdministrativeNeedStatus;
use Modules\Requests\Models\AdministrativeNeed;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Services\ApprovalEngine;

/**
 * Withdraws a pending administrative need (requester or submitter). ApprovalEngine::withdraw() re-checks
 * "still pending" under the instance lock, so a stale withdraw can never cancel a completed or rejected need.
 */
final readonly class WithdrawAdministrativeNeed
{
    public function __construct(private ApprovalEngine $engine) {}

    public function handle(AdministrativeNeed $need, User $user, ?string $reason): AdministrativeNeed
    {
        $instance = $need->approvalInstance;

        if ($need->status !== AdministrativeNeedStatus::Pending || ! $instance instanceof ApprovalInstance) {
            throw ValidationException::withMessages(['request' => __('requests.not_pending')]);
        }

        $this->engine->withdraw($instance, $user, $reason);

        return $need->refresh()->load(ShowAdministrativeNeed::RELATIONS);
    }
}
