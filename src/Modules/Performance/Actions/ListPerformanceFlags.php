<?php

declare(strict_types=1);

namespace Modules\Performance\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Performance\Services\PerformanceFlags;

/**
 * V46: the active employees that carry a performance indicator, within what the viewer may see: every employee for
 * `evaluations.view_all` (HR), otherwise the employees of the departments the viewer manages. Never the viewer
 * themself. Repeated ones first, then the lowest latest average.
 */
final readonly class ListPerformanceFlags
{
    public function __construct(private PerformanceFlags $flags) {}

    /**
     * @return LengthAwarePaginator<int, array{employee: Employee, flag: array{level: string, latest_average: float, months: list<array{year: int, month: int, average: float}>}}>
     */
    public function handle(User $viewer, ?string $level, int $page, int $perPage): LengthAwarePaginator
    {
        $query = Employee::query()->with(['department'])->where('status', EmployeeStatus::Active)
            ->when($viewer->employee_id !== null, fn ($q) => $q->where('id', '!=', $viewer->employee_id));

        if (! $viewer->can(Permission::EvaluationsViewAll->value)) {
            $query->whereIn('department_id', $viewer->employee?->managedDepartmentSubtreeIds() ?? []);
        }

        /** @var Collection<int, Employee> $employees */
        $employees = $query->get();
        /** @var list<string> $ids */
        $ids = $employees->pluck('id')->values()->all();
        $flagged = $this->flags->compute($ids);

        $rows = $employees
            ->filter(fn (Employee $e): bool => isset($flagged[$e->id]) && ($level === null || $flagged[$e->id]['level'] === $level))
            ->map(fn (Employee $e): array => ['employee' => $e, 'flag' => $flagged[$e->id]])
            ->sort(fn (array $a, array $b): int => [$a['flag']['level'] === PerformanceFlags::REPEATED ? 0 : 1, $a['flag']['latest_average'], $a['employee']->employee_number]
                <=> [$b['flag']['level'] === PerformanceFlags::REPEATED ? 0 : 1, $b['flag']['latest_average'], $b['employee']->employee_number])
            ->values();

        return new Paginator($rows->forPage($page, $perPage)->values()->all(), $rows->count(), $perPage, $page);
    }
}
