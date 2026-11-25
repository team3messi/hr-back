<?php

declare(strict_types=1);

namespace Modules\Workflow\Services;

use Illuminate\Support\Collection;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Workflow\Enums\ApprovalEventType;
use Modules\Workflow\Models\ApprovalEvent;
use Modules\Workflow\Models\ApprovalInstanceStep;
use Modules\Workflow\Models\Delegation;

/**
 * The facts StepAuthority::actingAs() and ApproverResolver::exclusionsForStep() read, fetched ONCE for a whole page of
 * pending steps (the approvals inbox), so a page costs the same number of queries whatever its size. Read-only and
 * short-lived: built for one GET and never used by a path that decides a step (those query live). The steps must have
 * `instance.steps` and `assignedEmployee` loaded.
 */
final readonly class StepFacts
{
    /**
     * @param  array<string, true>  $lastResort  step ids assigned as a last resort (no other approver)
     * @param  array<string, string|null>  $employeeOfUser  user id → employee id (submitters and earlier deciders)
     * @param  array<string, list<string>>  $subtrees  employee id → the department subtree they manage
     * @param  list<string>  $delegators  employees who delegated to the viewer today
     */
    public function __construct(
        private array $lastResort,
        private array $employeeOfUser,
        private array $subtrees,
        public array $delegators,
    ) {}

    /** @param  Collection<int, ApprovalInstanceStep>  $steps */
    public static function forPage(Collection $steps, User $viewer): self
    {
        $ids = $steps->pluck('id')->all();

        $lastResortIds = $ids === [] ? [] : ApprovalEvent::query()
            ->whereIn('approval_instance_step_id', $ids)
            ->where('type', ApprovalEventType::Assigned)
            ->where('meta->reason', 'no_other_approver')
            ->pluck('approval_instance_step_id')
            ->filter(fn (mixed $id): bool => is_string($id))
            ->all();
        $lastResort = array_fill_keys($lastResortIds, true);

        $userIds = $steps->flatMap(fn (ApprovalInstanceStep $step): array => [
            $step->instance->submitted_by_user_id,
            ...$step->instance->steps->pluck('decided_by_user_id')->all(),
        ])->filter(fn (mixed $id): bool => is_string($id))->unique()->values()->all();

        $employeeOfUser = $userIds === [] ? [] : User::query()->whereIn('id', $userIds)->pluck('employee_id', 'id')->all();

        $subtrees = [];

        foreach ($steps->map(fn (ApprovalInstanceStep $step): ?Employee => $step->assignedEmployee)->filter()->unique('id') as $assignee) {
            $roots = array_values(array_filter($assignee->managedDepartments()->pluck('id')->all(), is_string(...)));
            $subtrees[$assignee->id] = Department::subtreeIdsOf($roots);
        }

        $delegators = $viewer->employee_id === null ? [] : Delegation::query()
            ->activeOn(now())
            ->where('delegate_employee_id', $viewer->employee_id)
            ->pluck('delegator_employee_id')
            ->all();

        return new self($lastResort, $employeeOfUser, $subtrees, array_values($delegators));
    }

    public function isLastResort(ApprovalInstanceStep $step): bool
    {
        return isset($this->lastResort[$step->id]);
    }

    public function employeeOfUser(?string $userId): ?string
    {
        return $userId === null ? null : ($this->employeeOfUser[$userId] ?? null);
    }

    /** Employee::isManagerOf() from the prefetched subtree. */
    public function manages(Employee $manager, Employee $other): bool
    {
        return $other->id !== $manager->id && in_array($other->department_id, $this->subtrees[$manager->id] ?? [], true);
    }
}
