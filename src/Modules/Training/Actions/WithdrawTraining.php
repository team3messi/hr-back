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

/** POST trainings/{id}/withdraw (T3): the employee withdraws its own submission while it is under review; audited. */
final readonly class WithdrawTraining
{
    public function __construct(private AuditLogger $audit) {}

    public function handle(Training $training, User $actor): Training
    {
        return DB::transaction(function () use ($training, $actor): Training {
            $locked = TrainingAccess::lockUnderReview($training);

            $locked->forceFill(['status' => TrainingStatus::Withdrawn])->save();
            $this->audit->record(AuditAction::TrainingWithdrawn, $locked, meta: ['employee_id' => $locked->employee_id], actorUserId: $actor->id);

            return $locked->load('employee');
        });
    }
}
