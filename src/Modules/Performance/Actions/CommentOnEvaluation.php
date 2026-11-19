<?php

declare(strict_types=1);

namespace Modules\Performance\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Calendar\Exceptions\NoWorkingDayFound;
use Modules\Calendar\Services\WorkCalendar;
use Modules\Identity\Models\User;
use Modules\Performance\Enums\EvaluationStatus;
use Modules\Performance\Events\EvaluationCommented;
use Modules\Performance\Models\EmployeeEvaluation;
use Modules\Performance\Services\EvaluationAccess;
use Modules\Performance\Services\EvaluationLock;

/**
 * M3 / EV2: the employee adds ONE written comment or objection to their submitted (or acknowledged) evaluation,
 * within 5 working days of its submission. An objection notifies HR; grades never change automatically.
 */
final readonly class CommentOnEvaluation
{
    public const int WINDOW_WORKING_DAYS = 5;

    public function __construct(
        private EvaluationAccess $access,
        private EvaluationLock $locks,
        private WorkCalendar $calendar,
    ) {}

    public function handle(EmployeeEvaluation $evaluation, User $employee, string $comment, bool $isObjection): EmployeeEvaluation
    {
        if (trim($comment) === '') {
            throw ValidationException::withMessages(['comment' => __('performance.comment_required')]);
        }

        return DB::transaction(function () use ($evaluation, $employee, $comment, $isObjection): EmployeeEvaluation {
            $evaluation = $this->locks->lock($evaluation);
            $this->locks->authorize($this->access->isOwn($employee, $evaluation));
            $this->locks->requireStatus($evaluation, EvaluationStatus::Submitted, EvaluationStatus::Acknowledged);

            if ($evaluation->commented_at !== null) {
                throw ValidationException::withMessages(['comment' => __('performance.already_commented')]);
            }

            if ($evaluation->submitted_at === null || now()->toDateString() > $this->deadline($evaluation)) {
                throw ValidationException::withMessages(['comment' => __('performance.comment_window_passed')]);
            }

            $evaluation->forceFill(['employee_comment' => $comment, 'is_objection' => $isObjection, 'commented_at' => now()])->save();
            EvaluationCommented::dispatch($evaluation->id, $isObjection);

            return $evaluation;
        });
    }

    /** The last day (Y-m-d) a comment is accepted: the 5th working day after the submission. */
    public function deadline(EmployeeEvaluation $evaluation): string
    {
        $submitted = $evaluation->submitted_at ?? now();

        try {
            return $this->calendar->addWorkingDays($submitted, self::WINDOW_WORKING_DAYS)->toDateString();
        } catch (NoWorkingDayFound $e) {
            report($e);

            return $submitted->copy()->addDays(self::WINDOW_WORKING_DAYS)->toDateString();
        }
    }
}
