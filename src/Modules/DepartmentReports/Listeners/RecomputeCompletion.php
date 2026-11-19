<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Listeners;

use Illuminate\Support\Facades\DB;
use Modules\DepartmentReports\Models\DepartmentCycle;
use Modules\DepartmentReports\Services\DepartmentCompletion;
use Modules\Performance\Events\EvaluationReopened;
use Modules\Performance\Events\EvaluationSubmitted;

/** A form became done (submitted / excluded) or not done (reopened): recompute its evaluator's department cycles. */
final readonly class RecomputeCompletion
{
    public function __construct(private DepartmentCompletion $completion) {}

    public function handle(EvaluationSubmitted|EvaluationReopened $event): void
    {
        if ($event->evaluatorEmployeeId === null) {
            return; // evaluated by Administration: no department duty
        }

        $cycles = DepartmentCycle::query()->where('cycle_id', $event->cycleId)->where('manager_employee_id', $event->evaluatorEmployeeId)->get();

        foreach ($cycles as $cycle) {
            DB::transaction(fn () => $this->completion->recompute($cycle));
        }
    }
}
