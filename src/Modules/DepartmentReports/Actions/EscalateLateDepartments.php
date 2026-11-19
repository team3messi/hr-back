<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\DepartmentReports\Events\DepartmentsEscalated;
use Modules\DepartmentReports\Models\DepartmentCycle;
use Modules\DepartmentReports\Services\DepartmentCompletion;
use Modules\Performance\Contracts\EvaluationProgress;
use Modules\Performance\Models\PerformanceCycle;

/**
 * performance:escalate (daily): on (or after, if missed) a cycle's escalation day ("day 4"), ONCE: every
 * department not complete is flagged Late (kept even if it completes later, M8) and Administration gets one alert
 * listing them, with the open forms Administration evaluates itself.
 */
final readonly class EscalateLateDepartments
{
    public function __construct(
        private DepartmentCompletion $completion,
        private EvaluationProgress $progress,
    ) {}

    /** @return int cycles escalated */
    public function handle(CarbonImmutable $today): int
    {
        $due = PerformanceCycle::query()
            ->whereNotNull('opened_at')
            ->whereNull('escalated_at')
            ->whereDate('escalation_on', '<=', $today->toDateString())
            ->pluck('id');

        $escalated = 0;

        foreach ($due as $cycleId) {
            $escalated += DB::transaction(function () use ($cycleId): int {
                $cycle = PerformanceCycle::query()->whereKey($cycleId)->lockForUpdate()->firstOrFail();

                if ($cycle->escalated_at !== null) {
                    return 0;
                }

                $late = [];

                foreach (DepartmentCycle::query()->where('cycle_id', $cycle->id)->get() as $departmentCycle) {
                    $current = $this->completion->recompute($departmentCycle);

                    if (! $current->isComplete()) {
                        $current->forceFill(['is_late' => true, 'late_flagged_at' => now()])->save();
                        $late[] = $current->id;
                    }
                }

                $administration = $this->progress->forAdministration($cycle->id)->remaining();

                if ($late !== [] || $administration > 0) {
                    DepartmentsEscalated::dispatch($cycle->id, $late, $administration);
                }

                $cycle->forceFill(['escalated_at' => now()])->save();

                return 1;
            });
        }

        return $escalated;
    }
}
