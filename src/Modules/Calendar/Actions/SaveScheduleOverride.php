<?php

declare(strict_types=1);

namespace Modules\Calendar\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Calendar\Models\ScheduleOverride;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * Creates or updates an override. Rules: ends_on on or after starts_on; a newly chosen schedule
 * must be active (Q4); applies_to_everyone = true has no targets (switching to everyone clears
 * them), otherwise at least one department or employee target is required.
 */
final class SaveScheduleOverride
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<string>|null  $departmentIds  null = keep the current department targets
     * @param  list<string>|null  $employeeIds  null = keep the current employee targets
     */
    public function handle(?ScheduleOverride $override, array $attributes, ?array $departmentIds, ?array $employeeIds, ?User $actor = null): ScheduleOverride
    {
        $override ??= new ScheduleOverride;
        $override->fill($attributes);

        $targetsSent = ($departmentIds ?? []) !== [] || ($employeeIds ?? []) !== [];
        $currentDepartments = $override->exists ? $this->currentTargets($override, 'department_id') : [];
        $currentEmployees = $override->exists ? $this->currentTargets($override, 'employee_id') : [];
        $departmentIds ??= $currentDepartments;
        $employeeIds ??= $currentEmployees;
        $targetsChanged = $this->differs($departmentIds, $currentDepartments) || $this->differs($employeeIds, $currentEmployees);

        $this->applyApprovalRule($override, $actor, $targetsChanged);

        $this->validateState($override, $targetsSent, $departmentIds !== [] || $employeeIds !== []);

        if ($override->applies_to_everyone) {
            $departmentIds = $employeeIds = [];
        }

        return DB::transaction(function () use ($override, $departmentIds, $employeeIds): ScheduleOverride {
            $isNew = ! $override->exists;
            $oldDepartments = $isNew ? [] : $this->currentTargets($override, 'department_id');
            $oldEmployees = $isNew ? [] : $this->currentTargets($override, 'employee_id');

            $override->save();
            $override->targets()->delete();

            foreach ($departmentIds as $departmentId) {
                $override->targets()->create(['department_id' => $departmentId]);
            }

            foreach ($employeeIds as $employeeId) {
                $override->targets()->create(['employee_id' => $employeeId]);
            }

            // Security audit P-A01: targets are re-created, so the change is audited explicitly (who was added / removed).
            $diff = [
                'added_employee_ids' => array_values(array_diff($employeeIds, $oldEmployees)),
                'removed_employee_ids' => array_values(array_diff($oldEmployees, $employeeIds)),
                'added_department_ids' => array_values(array_diff($departmentIds, $oldDepartments)),
                'removed_department_ids' => array_values(array_diff($oldDepartments, $departmentIds)),
            ];

            if (array_filter($diff) !== []) {
                $this->audit->record(
                    AuditAction::Updated,
                    $override,
                    old: ['employee_ids' => $oldEmployees, 'department_ids' => $oldDepartments],
                    new: ['employee_ids' => $employeeIds, 'department_ids' => $departmentIds],
                    meta: ['operation' => 'override_targets_changed', ...$diff],
                );
            }

            return $override->load(['schedule', 'targets.department', 'targets.employee']);
        });
    }

    /**
     * H-31 / H-32 (owner): ANY override that covers dates BEFORE today (company-wide, departments or named employees)
     * waits for a second person (another HR member, the CEO or the Deputy CEO); a future-only one applies at once.
     * Re-evaluated whenever its dates, schedule, scope or targets change.
     */
    private function applyApprovalRule(ScheduleOverride $override, ?User $actor, bool $targetsChanged): void
    {
        $touchesPast = $override->starts_on->lessThan(now()->startOfDay());
        $relevantChange = ! $override->exists || $targetsChanged || $override->isDirty(['starts_on', 'ends_on', 'applies_to_everyone', 'work_schedule_id']);

        if ($touchesPast && ($relevantChange || $override->isPending())) {
            $override->forceFill(['approval_status' => ScheduleOverride::PENDING, 'requested_by_user_id' => $actor?->id, 'approved_by_user_id' => null, 'approved_at' => null]);
        } elseif (! $touchesPast && $relevantChange) {
            $override->forceFill(['approval_status' => ScheduleOverride::APPROVED, 'requested_by_user_id' => $actor?->id]);
        }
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

    /**
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    private function differs(array $a, array $b): bool
    {
        $norm = fn (array $ids): array => array_values(array_unique(array_map(strtolower(...), $ids)));
        [$a, $b] = [$norm($a), $norm($b)];
        sort($a);
        sort($b);

        return $a !== $b;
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
