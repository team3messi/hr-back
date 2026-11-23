<?php

declare(strict_types=1);

namespace Modules\Training\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Modules\Training\Enums\TrainingStatus;
use Modules\Training\Models\Training;
use Modules\Training\Services\TrainingAccess;
use Modules\Training\Services\TrainingNotifier;

/**
 * POST trainings/{id}/reject {reason} (T1, T3): HR rejects a training under review with a reason (who may:
 * TrainingAccess::mayDecide, checked by the controller). Final: the employee submits a new one. Audited; the employee
 * is notified with the reason after commit (T8).
 */
final readonly class RejectTraining
{
    public function __construct(private AuditLogger $audit, private TrainingNotifier $notifier) {}

    public function handle(Training $training, User $actor, string $reason): Training
    {
        return DB::transaction(function () use ($training, $actor, $reason): Training {
            $locked = TrainingAccess::lockUnderReview($training);
            $locked->forceFill([
                'status' => TrainingStatus::Rejected,
                'rejection_reason' => $reason,
                'decided_by_user_id' => $actor->id,
                'decided_at' => now(),
            ])->save();

            $this->audit->record(AuditAction::TrainingRejected, $locked, new: ['rejection_reason' => $reason], meta: [
                'employee_id' => $locked->employee_id,
            ], actorUserId: $actor->id);

            DB::afterCommit(fn () => $this->notifier->rejected($locked));

            return $locked->load('employee');
        });
    }
}
