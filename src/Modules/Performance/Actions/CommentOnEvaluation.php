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
use Modules\Shared\Services\Settings;

/**
 * M3 / EV2: the employee adds ONE written comment or objection to their submitted (or acknowledged) evaluation,
 * within N working days of its submission (setting performance_comment_window_working_days, default 5, Phase 9 V14).
 * An objection notifies HR; grades never change automatically.
 */
final readonly class CommentOnEvaluation
{
    public const string WINDOW_SETTING = 'performance_comment_window_working_days';

    public function __construct(
        private EvaluationAccess $access,
        private EvaluationLock $locks,
        private WorkCalendar $calendar,
        private Settings $settings,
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

    /** The last day (Y-m-d) a comment is accepted: the Nth working day after the submission. */
    public function deadline(EmployeeEvaluation $evaluation): string
    {
        $submitted = $evaluation->submitted_at ?? now();
        $days = $this->windowWorkingDays();

        try {
            return $this->calendar->addWorkingDays($submitted, $days)->toDateString();
        } catch (NoWorkingDayFound $e) {
            report($e);

            return $submitted->copy()->addDays($days)->toDateString();
        }
    }

    public function windowWorkingDays(): int
    {
        $days = $this->settings->get(self::WINDOW_SETTING);

        return is_numeric($days) ? max(1, (int) $days) : 5;
    }
}
