<?php

declare(strict_types=1);

namespace Modules\Performance\Actions;

use Modules\Attendance\Contracts\MonthlyTotals;
use Modules\Identity\Models\User;
use Modules\Performance\Enums\EvaluationStatus;
use Modules\Performance\Models\EmployeeEvaluation;
use Modules\Performance\Services\AttendanceSnapshot;
use Modules\Performance\Services\EvaluationAccess;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * One evaluation with the month's attendance: the frozen snapshot once submitted, live totals while a draft (§10).
 * Not visible → 404.
 */
final readonly class ShowEvaluation
{
    public function __construct(
        private EvaluationAccess $access,
        private MonthlyTotals $totals,
    ) {}

    /** @return array{evaluation: EmployeeEvaluation, attendance: array<string, int|string>|null} */
    public function handle(string $id, User $user): array
    {
        $evaluation = EmployeeEvaluation::query()->with(['cycle', 'employee', 'department', 'evaluator', 'scores', 'hrRespondedBy'])->find($id);

        if ($evaluation === null || ! $this->access->canView($user, $evaluation)) {
            throw new NotFoundHttpException;
        }

        // Attendance totals are monthly: a weekly or custom form (V55) shows none.
        $attendance = $evaluation->status === EvaluationStatus::Draft && $evaluation->isMonthly()
            ? AttendanceSnapshot::from($this->totals->forEmployee($evaluation->employee, $evaluation->cycle->year, $evaluation->cycle->month))
            : $evaluation->attendance_snapshot;

        return ['evaluation' => $evaluation, 'attendance' => $attendance];
    }
}
