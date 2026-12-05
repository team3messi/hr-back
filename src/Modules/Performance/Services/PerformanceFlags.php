<?php

declare(strict_types=1);

namespace Modules\Performance\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Performance\Enums\EvaluationStatus;

/**
 * V46: the performance indicators of an employee, from the monthly evaluation averages (out of 10).
 *  - `low`: the latest evaluated month averaged 7 or less;
 *  - `repeated`: the month before it (the calendar month right before, never a gap) also averaged 7 or less.
 * Only the last {@see self::RECENT_MONTHS} months count (an old low month is not a flag). Excluded and draft forms
 * have no average. Seen only by who may see the employee's evaluations: `evaluations.view_all` (HR) and the employee's
 * managers; never by the employee themself.
 *
 * The service keeps what it computed for the request (a list asks once for the whole page).
 */
final class PerformanceFlags
{
    public const float THRESHOLD = 7.0;

    public const int RECENT_MONTHS = 3;

    public const string LOW = 'low';

    public const string REPEATED = 'repeated';

    /** @var array<string, array{level: string, latest_average: float, months: list<array{year: int, month: int, average: float}>}|null> */
    private array $computed = [];

    /** @var list<string>|null the viewer's managed department ids (subtrees), once per request */
    private ?array $managed = null;

    private ?string $managedFor = null;

    public function mayView(User $viewer, Employee $employee): bool
    {
        if (! $viewer->is_active || $viewer->employee_id === $employee->id) {
            return false;
        }

        if ($viewer->can(Permission::EvaluationsViewAll->value)) {
            return true;
        }

        if ($this->managedFor !== $viewer->id) {
            $this->managed = $viewer->employee?->managedDepartmentSubtreeIds() ?? [];
            $this->managedFor = $viewer->id;
        }

        return in_array($employee->department_id, $this->managed ?? [], true);
    }

    /**
     * Computes (once) the flags of these employees, so the next `flagOf()` calls cost nothing.
     *
     * @param  list<string>  $employeeIds
     */
    public function preload(array $employeeIds): void
    {
        $missing = array_values(array_filter($employeeIds, fn (string $id): bool => ! array_key_exists($id, $this->computed)));

        if ($missing === []) {
            return;
        }

        $flagged = $this->compute($missing);

        foreach ($missing as $id) {
            $this->computed[$id] = $flagged[$id] ?? null;
        }
    }

    /** @return array{level: string, latest_average: float, months: list<array{year: int, month: int, average: float}>}|null */
    public function flagOf(string $employeeId): ?array
    {
        $this->preload([$employeeId]);

        return $this->computed[$employeeId];
    }

    /**
     * Flags of the employees that have one (the others are absent).
     *
     * @param  list<string>  $employeeIds
     * @return array<string, array{level: string, latest_average: float, months: list<array{year: int, month: int, average: float}>}>
     */
    public function compute(array $employeeIds, ?Carbon $now = null): array
    {
        if ($employeeIds === []) {
            return [];
        }

        $now ??= now();
        $floor = $now->copy()->startOfMonth()->subMonths(self::RECENT_MONTHS - 1);

        $rows = DB::table('employee_evaluations as e')
            ->join('performance_cycles as c', 'c.id', '=', 'e.cycle_id')
            ->join('employee_evaluation_scores as s', 's.evaluation_id', '=', 'e.id')
            ->whereIn('e.employee_id', $employeeIds)
            ->where('e.period_type', 'monthly') // V55: indicators count monthly forms only
            ->whereIn('e.status', [EvaluationStatus::Submitted->value, EvaluationStatus::Acknowledged->value])
            ->where(fn ($q) => $q->where('c.year', '>', $floor->year)->orWhere(fn ($q2) => $q2->where('c.year', $floor->year)->where('c.month', '>=', $floor->month)))
            ->groupBy('e.employee_id', 'c.year', 'c.month')
            ->orderBy('e.employee_id')->orderByDesc('c.year')->orderByDesc('c.month')
            ->selectRaw('e.employee_id as employee_id, c.year as year, c.month as month, avg(s.grade) as average')
            ->get();

        $byEmployee = [];

        foreach ($rows as $row) {
            $byEmployee[(string) $row->employee_id][] = ['year' => (int) $row->year, 'month' => (int) $row->month, 'average' => round((float) $row->average, 2)];
        }

        $flags = [];

        foreach ($byEmployee as $id => $months) {
            $latest = $months[0];

            if ($latest['average'] > self::THRESHOLD) {
                continue;
            }

            $previous = $months[1] ?? null;
            $repeated = $previous !== null
                && $previous['average'] <= self::THRESHOLD
                && ($previous['year'] * 12 + $previous['month']) === ($latest['year'] * 12 + $latest['month'] - 1);

            $flags[$id] = [
                'level' => $repeated ? self::REPEATED : self::LOW,
                'latest_average' => $latest['average'],
                'months' => array_slice($months, 0, 2),
            ];
        }

        return $flags;
    }
}
