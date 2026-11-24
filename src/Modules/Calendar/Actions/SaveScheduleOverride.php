<?php

declare(strict_types=1);

namespace Modules\Calendar\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Calendar\Events\ScheduleOverridePending;
use Modules\Calendar\Models\ScheduleOverride;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Calendar\Services\OverrideWorkdayStart;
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
    public function __construct(private readonly AuditLogger $audit, private readonly OverrideWorkdayStart $start) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<string>|null  $departmentIds  null = keep the current department targets
     * @param  list<string>|null  $employeeIds  null = keep the current employee targets
     */
    public function handle(?ScheduleOverride $override, array $attributes, ?array $departmentIds, ?array $employeeIds, ?User $actor = null): ScheduleOverride
    {
        $override ??= new ScheduleOverride;

        // H-32 delete: while a deletion waits for a second person, the override can't be edited.
        if ($override->isDeletionPending()) {
            throw ValidationException::withMessages(['override' => __('calendar.override_deletion_pending')]);
        }

        // H-32 edit: an APPLIED override (stored, approved) keeps applying while an edit that needs a second person waits.
        $applied = $override->exists && ! $override->isPending();
        $storedTouchesPast = $applied && $this->start->touchesWorkedHours($override);

        $override->fill($attributes);

        $targetsSent = ($departmentIds ?? []) !== [] || ($employeeIds ?? []) !== [];
        $currentDepartments = $override->exists ? $this->currentTargets($override, 'department_id') : [];
        $currentEmployees = $override->exists ? $this->currentTargets($override, 'employee_id') : [];
        $departmentIds ??= $currentDepartments;
        $employeeIds ??= $currentEmployees;
        $targetsChanged = $this->differs($departmentIds, $currentDepartments) || $this->differs($employeeIds, $currentEmployees);

        $this->applyApprovalRule($override, $actor, $targetsChanged, [...$departmentIds, ...$currentDepartments], [...$employeeIds, ...$currentEmployees], $storedTouchesPast);

        $this->validateState($override, $targetsSent, $departmentIds !== [] || $employeeIds !== []);

        if ($override->applies_to_everyone) {
            $departmentIds = $employeeIds = [];
        }

        if ($applied && $override->isPending()) {
            $proposed = $this->propose($override, $departmentIds, $employeeIds, $actor);
            ScheduleOverridePending::dispatch($proposed->id, ScheduleOverridePending::CHANGES, $actor?->id);

            return $proposed;
        }

        // Any direct edit replaces a waiting proposal.
        $override->forceFill(['pending_changes' => null, 'pending_changes_requested_by_user_id' => null, 'pending_changes_requested_at' => null]);

        $saved = $this->persist($override, $departmentIds, $employeeIds);

        if ($saved->isPending()) {
            ScheduleOverridePending::dispatch($saved->id, ScheduleOverridePending::CREATE, $actor?->id);
        }

        return $saved;
    }

    /**
     * H-32 edit: the second person approves the proposed edit: it becomes the applied version (the approver is never the
     * person who proposed it: ApproveScheduleOverride::mayApprove).
     */
    public function applyPendingChanges(ScheduleOverride $override, User $approver): ScheduleOverride
    {
        $proposal = $override->pending_changes;

        if ($proposal === null) {
            throw ValidationException::withMessages(['override' => __('calendar.override_not_pending')]);
        }

        $override->fill([
            'work_schedule_id' => $proposal['work_schedule_id'], 'name_ar' => $proposal['name_ar'], 'name_en' => $proposal['name_en'],
            'starts_on' => $proposal['starts_on'], 'ends_on' => $proposal['ends_on'], 'applies_to_everyone' => $proposal['applies_to_everyone'],
        ])->forceFill([
            'approval_status' => ScheduleOverride::APPROVED,
            'requested_by_user_id' => $override->pending_changes_requested_by_user_id,
            'approved_by_user_id' => $approver->id,
            'approved_at' => now(),
            'pending_changes' => null,
            'pending_changes_requested_by_user_id' => null,
            'pending_changes_requested_at' => null,
        ]);

        $this->audit->record(AuditAction::Updated, $override, new: $proposal, meta: ['operation' => 'override_changes_approved'], actorUserId: $approver->id);

        return $this->persist($override, $proposal['department_ids'], $proposal['employee_ids']);
    }

    /**
     * Stores the edit as a proposal; the row and its targets stay as they are (and keep applying).
     *
     * @param  list<string>  $departmentIds
     * @param  list<string>  $employeeIds
     */
    private function propose(ScheduleOverride $override, array $departmentIds, array $employeeIds, ?User $actor): ScheduleOverride
    {
        $proposal = [
            'work_schedule_id' => $override->work_schedule_id,
            'name_ar' => $override->name_ar,
            'name_en' => $override->name_en,
            'starts_on' => $override->starts_on->toDateString(),
            'ends_on' => $override->ends_on->toDateString(),
            'applies_to_everyone' => $override->applies_to_everyone,
            'department_ids' => $departmentIds,
            'employee_ids' => $employeeIds,
        ];

        return DB::transaction(function () use ($override, $proposal, $actor): ScheduleOverride {
            $override->refresh(); // drop the edit from the row: the applied version stays
            $override->forceFill(['pending_changes' => $proposal, 'pending_changes_requested_by_user_id' => $actor?->id, 'pending_changes_requested_at' => now()])->save();
            $this->audit->record(AuditAction::Updated, $override, new: $proposal, meta: ['operation' => 'override_changes_requested'], actorUserId: $actor?->id);

            return $override->load(['schedule', 'targets.department', 'targets.employee']);
        });
    }

    /**
     * @param  list<string>  $departmentIds
     * @param  list<string>  $employeeIds
     */
    private function persist(ScheduleOverride $override, array $departmentIds, array $employeeIds): ScheduleOverride
    {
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
     *
     * @param  list<string>  $departmentIds
     * @param  list<string>  $employeeIds
     */
    private function applyApprovalRule(ScheduleOverride $override, ?User $actor, bool $targetsChanged, array $departmentIds, array $employeeIds, bool $storedTouchesPast = false): void
    {
        $today = now()->startOfDay();
        // H-33: an override that covers TODAY (now, or before this edit) counts as the past once any target's workday has
        // already started (all off → at once). Targets = the new ones AND the removed ones.
        $original = fn (string $key): ?CarbonImmutable => $override->exists && $override->getOriginal($key) !== null ? CarbonImmutable::parse($override->getOriginal($key)) : null;
        $coveredToday = $original('starts_on')?->lessThanOrEqualTo($today) === true && $original('ends_on')?->greaterThanOrEqualTo($today) === true;
        $everyone = $override->applies_to_everyone || ($override->exists && (bool) $override->getOriginal('applies_to_everyone'));
        // H-32 edit: changing an applied version that covers worked hours counts too (e.g. shrinking it to future dates).
        $touchesPast = $storedTouchesPast
            || $override->starts_on->lessThan($today)
            || (($override->starts_on->isSameDay($today) || $coveredToday) && $this->start->anyWorkdayStarted($everyone, $departmentIds, $employeeIds));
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
