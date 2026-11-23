<?php

declare(strict_types=1);

namespace Modules\Training\Policies;

use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Training\Models\Training;
use Modules\Training\Services\TrainingAccess;

/** The trainings' rules (T1–T5), for the endpoints and the resource's `abilities` alike. */
final class TrainingPolicy
{
    public function __construct(private readonly TrainingAccess $access) {}

    /** HR adds one for any employee; everyone else submits its own (T1, T5: a head never for others). */
    public function createFor(User $user, ?string $employeeId): bool
    {
        return $employeeId === null
            ? $user->employee_id !== null
            : ($user->can(Permission::TrainingManage->value) || ($user->employee_id !== null && strtolower($user->employee_id) === strtolower($employeeId)));
    }

    public function view(User $user, Training $training): bool
    {
        return $this->access->mayView($user, $training);
    }

    public function decide(User $user, Training $training): bool
    {
        return $training->isUnderReview() && $this->access->mayDecide($user, $training);
    }

    public function withdraw(User $user, Training $training): bool
    {
        return $training->isUnderReview() && $this->access->isOwner($user, $training);
    }

    public function certificate(User $user, Training $training): bool
    {
        return $training->certificate_path !== null && $this->access->mayView($user, $training);
    }
}
