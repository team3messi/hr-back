<?php

declare(strict_types=1);

namespace Modules\Calendar\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Calendar\Enums\AssignmentScope;
use Modules\Calendar\Models\ScheduleAssignment;
use Modules\Calendar\Models\WorkSchedule;

/**
 * Creates or updates a schedule assignment. Rules: scope/target consistency; effective_to on or
 * after effective_from; a newly chosen schedule must be active (Q4); no overlapping effective
 * ranges for the same target (company, one department or one employee).
 */
final class SaveScheduleAssignment
{
    /** @param  array<string, mixed>  $attributes */
    public function handle(?ScheduleAssignment $assignment, array $attributes): ScheduleAssignment
    {
        $assignment ??= new ScheduleAssignment;
        $assignment->fill($attributes);

        $this->validateState($assignment);

        return DB::transaction(function () use ($assignment): ScheduleAssignment {
            // Serialize writers for the same target so two requests cannot both pass the overlap check.
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['schedule_assignment:'.$this->targetKey($assignment)]);

            $this->assertNoOverlap($assignment);

            $assignment->save();

            return $assignment->load(['schedule', 'department', 'employee']);
        });
    }

    private function validateState(ScheduleAssignment $assignment): void
    {
        $errors = [];

        $needsDepartment = $assignment->scope === AssignmentScope::Department;
        $needsEmployee = $assignment->scope === AssignmentScope::Employee;

        if ($needsDepartment && $assignment->department_id === null) {
            $errors['department_id'] = __('calendar.department_required');
        } elseif (! $needsDepartment && $assignment->department_id !== null) {
            $errors['department_id'] = __('calendar.department_not_allowed');
        }

        if ($needsEmployee && $assignment->employee_id === null) {
            $errors['employee_id'] = __('calendar.employee_required');
        } elseif (! $needsEmployee && $assignment->employee_id !== null) {
            $errors['employee_id'] = __('calendar.employee_not_allowed');
        }

        if ($assignment->effective_to !== null && $assignment->effective_to->lessThan($assignment->effective_from)) {
            $errors['effective_to'] = __('calendar.effective_to_before_from');
        }

        if ($assignment->isDirty('work_schedule_id') && ! WorkSchedule::query()->whereKey($assignment->work_schedule_id)->where('is_active', true)->exists()) {
            $errors['work_schedule_id'] = __('calendar.schedule_inactive');
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function assertNoOverlap(ScheduleAssignment $assignment): void
    {
        $overlaps = ScheduleAssignment::query()
            ->where('scope', $assignment->scope)
            ->where('department_id', $assignment->department_id)
            ->where('employee_id', $assignment->employee_id)
            ->when($assignment->exists, fn ($query) => $query->whereKeyNot($assignment->id))
            ->overlapping($assignment->effective_from->toDateString(), $assignment->effective_to?->toDateString())
            ->exists();

        if ($overlaps) {
            throw ValidationException::withMessages(['effective_from' => __('calendar.assignment_overlap')]);
        }
    }

    private function targetKey(ScheduleAssignment $assignment): string
    {
        return $assignment->scope->value.':'.($assignment->department_id ?? $assignment->employee_id ?? 'company');
    }
}
