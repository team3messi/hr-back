<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\DepartmentReports\Events\DepartmentsEscalated;
use Modules\DepartmentReports\Models\DepartmentCycle;
use Modules\DepartmentReports\Services\CycleCalendar;
use Modules\DepartmentReports\Services\DepartmentCompletion;
use Modules\Performance\Contracts\EvaluationProgress;
use Modules\Performance\Models\PerformanceCycle;

/**
 * performance:escalate (every 15 minutes): from performance_escalation_time on a cycle's escalation day ("day 4";
 * any time after it, if missed), ONCE: every
 * department not complete is flagged Late (kept even if it completes later, M8) and HR gets one alert
 * listing them, with the open forms HR evaluates itself.
 */
final readonly class EscalateLateDepartments
{
    public function __construct(
        private DepartmentCompletion $completion,
        private EvaluationProgress $progress,
        private CycleCalendar $calendar,
    ) {}

    /** @return int cycles escalated */
    public function handle(CarbonImmutable $now): int
    {
        // On the escalation day itself only from the escalation time; any later day at once (catch-up).
        $lastDay = $now->format('H:i') >= $this->calendar->escalationTime() ? $now->startOfDay() : $now->startOfDay()->subDay();

        $due = PerformanceCycle::query()
            ->whereNotNull('opened_at')
            ->whereNull('escalated_at')
            ->whereDate('escalation_on', '<=', $lastDay->toDateString())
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
