<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Illuminate\Validation\ValidationException;
use Modules\Attendance\Enums\CorrectionStatus;
use Modules\Attendance\Models\FingerprintCorrection;
use Modules\Identity\Models\User;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Services\ApprovalEngine;

/** Withdraws a pending correction (employee or submitter); the engine re-checks "pending" under its lock. */
final readonly class WithdrawFingerprintCorrection
{
    public function __construct(private ApprovalEngine $engine) {}

    public function handle(FingerprintCorrection $correction, User $user, ?string $reason): FingerprintCorrection
    {
        $instance = $correction->approvalInstance;

        if ($correction->status !== CorrectionStatus::Pending || ! $instance instanceof ApprovalInstance) {
            throw ValidationException::withMessages(['request' => __('attendance_corrections.not_pending')]);
        }

        $this->engine->withdraw($instance, $user, $reason);

        return $correction->refresh()->load(ShowFingerprintCorrection::RELATIONS);
    }
}
