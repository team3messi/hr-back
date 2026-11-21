<?php

declare(strict_types=1);

namespace Modules\Workflow\Actions;

use Modules\Workflow\Enums\ApproverKind;
use Modules\Workflow\Enums\StepStatus;
use Modules\Workflow\Models\ApprovalInstanceStep;
use Modules\Workflow\Services\ApprovalEngine;
use Throwable;

/**
 * Re-resolves pending department-manager steps whose manager can no longer handle them (no longer the manager of
 * that department, or no usable account). Run for the affected employees right after a manager change or a
 * termination. Absence is not a reason any more (V12: a manager on leave keeps their approvals).
 */
final readonly class RerouteIneligibleApprovers
{
    public function __construct(private ApprovalEngine $engine) {}

    /**
     * @param  list<string>|null  $assignedEmployeeIds  only the steps assigned to these employees (null = all)
     * @return array{rerouted: int, failed: int}
     */
    public function handle(?array $assignedEmployeeIds = null): array
    {
        $stepIds = ApprovalInstanceStep::query()
            ->where('status', StepStatus::Pending)
            ->where('approver_kind', ApproverKind::DepartmentManager)
            ->whereNotNull('assigned_employee_id')
            ->when($assignedEmployeeIds !== null, fn ($query) => $query->whereIn('assigned_employee_id', $assignedEmployeeIds))
            ->orderBy('activated_at')
            ->pluck('id');

        $counts = ['rerouted' => 0, 'failed' => 0];

        foreach ($stepIds as $stepId) {
            try {
                $counts['rerouted'] += $this->engine->rerouteIfIneligible($stepId) ? 1 : 0;
            } catch (Throwable $e) {
                report($e);
                $counts['failed']++;
            }
        }

        return $counts;
    }
}
