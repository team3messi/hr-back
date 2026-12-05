<?php

declare(strict_types=1);

namespace Modules\Performance\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Attendance\Contracts\MonthlyTotals;
use Modules\Identity\Models\User;
use Modules\Performance\Enums\EvaluationStatus;
use Modules\Performance\Events\EvaluationSubmitted;
use Modules\Performance\Models\EmployeeEvaluation;
use Modules\Performance\Services\AttendanceSnapshot;
use Modules\Performance\Services\EvaluationAccess;
use Modules\Performance\Services\EvaluationLock;

/**
 * The evaluator submits a draft with every criterion of the cycle graded. The month's attendance totals are frozen on
 * the form now (the month is final by then). Locked afterwards; the employee is told (DepartmentReports' listener).
 */
final readonly class SubmitEvaluation
{
    public function __construct(
        private EvaluationAccess $access,
        private EvaluationLock $locks,
        private MonthlyTotals $attendance,
    ) {}

    public function handle(EmployeeEvaluation $evaluation, User $evaluator): EmployeeEvaluation
    {
        return DB::transaction(function () use ($evaluation, $evaluator): EmployeeEvaluation {
            $evaluation = $this->locks->lock($evaluation);
            $this->locks->authorize($this->access->canEvaluate($evaluator, $evaluation));
            $this->locks->requireStatus($evaluation, EvaluationStatus::Draft);

            $graded = $evaluation->scores()->pluck('criterion_id')->all();
            $missing = array_values(array_diff($evaluation->cycle->criterionIds(), $graded));

            if ($missing !== []) {
                throw ValidationException::withMessages(['scores' => __('performance.scores_incomplete', ['count' => count($missing)])]);
            }

            $cycle = $evaluation->cycle;

            $evaluation->forceFill([
                'status' => EvaluationStatus::Submitted,
                // Attendance totals are monthly: a weekly or custom form (V55) keeps none.
                'attendance_snapshot' => $evaluation->isMonthly()
                    ? AttendanceSnapshot::from($this->attendance->forEmployee($evaluation->employee, $cycle->year, $cycle->month))
                    : null,
                'submitted_by_user_id' => $evaluator->id,
                'submitted_at' => now(),
            ])->save();

            EvaluationSubmitted::dispatch($evaluation->id, $evaluation->cycle_id, $evaluation->department_id, $evaluation->evaluator_employee_id);

            return $evaluation;
        });
    }
}
