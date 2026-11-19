<?php

declare(strict_types=1);

namespace Modules\Calendar\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Calendar\Models\ScheduleOverride;
use Modules\Calendar\Models\WorkSchedule;

/**
 * Creates or updates an override. Rules: ends_on on or after starts_on; a newly chosen schedule
 * must be active (Q4); applies_to_everyone = true has no targets (switching to everyone clears
 * them), otherwise at least one department or employee target is required.
 */
final class SaveScheduleOverride
{
    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<string>|null  $departmentIds  null = keep the current department targets
     * @param  list<string>|null  $employeeIds  null = keep the current employee targets
     */
    public function handle(?ScheduleOverride $override, array $attributes, ?array $departmentIds, ?array $employeeIds): ScheduleOverride
    {
        $override ??= new ScheduleOverride;
        $override->fill($attributes);

        $targetsSent = ($departmentIds ?? []) !== [] || ($employeeIds ?? []) !== [];
        $departmentIds ??= $this->currentTargets($override, 'department_id');
        $employeeIds ??= $this->currentTargets($override, 'employee_id');

        $this->validateState($override, $targetsSent, $departmentIds !== [] || $employeeIds !== []);

        if ($override->applies_to_everyone) {
            $departmentIds = $employeeIds = [];
        }

        return DB::transaction(function () use ($override, $departmentIds, $employeeIds): ScheduleOverride {
            $override->save();
            $override->targets()->delete();

            foreach ($departmentIds as $departmentId) {
                $override->targets()->create(['department_id' => $departmentId]);
            }

            foreach ($employeeIds as $employeeId) {
                $override->targets()->create(['employee_id' => $employeeId]);
            }

            return $override->load(['schedule', 'targets.department', 'targets.employee']);
        });
    }

    /**
     * @param  bool  $targetsSent  non-empty targets were sent in this request
     * @param  bool  $hasTargets  the override would have targets (sent or kept)
     */
    private function validateState(ScheduleOverride $override, bool $targetsSent, bool $hasTargets): void
    {
        $errors = [];

        if ($override->ends_on->lessThan($override->starts_on)) {
            $errors['ends_on'] = __('calendar.ends_before_starts');
        }

        if ($override->isDirty('work_schedule_id') && ! WorkSchedule::query()->whereKey($override->work_schedule_id)->where('is_active', true)->exists()) {
            $errors['work_schedule_id'] = __('calendar.schedule_inactive');
        }

        if ($override->applies_to_everyone && $targetsSent) {
            $errors['applies_to_everyone'] = __('calendar.override_targets_not_allowed');
        }

        if (! $override->applies_to_everyone && ! $hasTargets) {
            $errors['department_ids'] = __('calendar.override_targets_required');
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** @return list<string> */
    private function currentTargets(ScheduleOverride $override, string $column): array
    {
        if (! $override->exists) {
            return [];
        }

        return array_values(array_filter(
            $override->targets()->pluck($column)->all(),
            is_string(...),
        ));
    }
}
