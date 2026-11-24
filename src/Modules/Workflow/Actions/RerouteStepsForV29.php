<?php

declare(strict_types=1);

namespace Modules\Workflow\Actions;

use Modules\Workflow\Enums\ApproverKind;
use Modules\Workflow\Enums\InstanceStatus;
use Modules\Workflow\Enums\StepStatus;
use Modules\Workflow\Models\ApprovalInstanceStep;
use Modules\Workflow\Services\ApprovalEngine;
use Throwable;

/**
 * V29, run once on deploy: re-routes the open steps that an older engine gave to the CEO, the Deputy CEO or a manager
 * outside the requester's own department (ApprovalEngine::rerouteForV29), and turns WAITING ceo / deputy_ceo snapshot
 * steps into HR steps. Each pending step in its own transaction; a failing
 * step is reported and the run goes on. Decided steps are never touched; a second run changes nothing.
 */
final readonly class RerouteStepsForV29
{
    public function __construct(private ApprovalEngine $engine) {}

    /** @return array{rerouted: int, failed: int} */
    public function handle(): array
    {
        $counts = ['rerouted' => 0, 'failed' => 0];

        // Waiting executive-role snapshots of open instances become HR steps (they activate through role() anyway).
        $counts['rerouted'] += ApprovalInstanceStep::query()
            ->where('status', StepStatus::Waiting)
            ->where('approver_kind', ApproverKind::Role)
            ->whereIn('approver_role', ['ceo', 'deputy_ceo'])
            ->whereHas('instance', fn ($q) => $q->where('status', InstanceStatus::Pending))
            ->update(['approver_role' => 'hr', 'updated_at' => now()]);

        $stepIds = ApprovalInstanceStep::query()
            ->where('status', StepStatus::Pending)
            ->whereHas('instance', fn ($q) => $q->where('status', InstanceStatus::Pending))
            ->where(fn ($q) => $q->whereIn('assigned_role', ['ceo', 'deputy_ceo'])
                ->orWhere(fn ($m) => $m->where('approver_kind', ApproverKind::DepartmentManager)->whereNotNull('assigned_employee_id')))
            ->orderBy('id')
            ->pluck('id');

        foreach ($stepIds as $stepId) {
            try {
                $counts['rerouted'] += $this->engine->rerouteForV29($stepId) ? 1 : 0;
            } catch (Throwable $e) {
                report($e);
                $counts['failed']++;
            }
        }

        return $counts;
    }
}
