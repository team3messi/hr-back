<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Sections;

use Carbon\CarbonImmutable;
use Modules\DepartmentReports\Contracts\ReportSection;
use Modules\Leave\Enums\LeaveRequestStatus;
use Modules\Leave\Models\LeaveRequestDay;
use Modules\Leave\Models\LeaveType;
use Modules\Organization\Models\Department;

/** Leave taken in the month by the direct staff (approved / completed, active days), per employee and type. */
final class LeaveSection implements ReportSection
{
    public function key(): string
    {
        return 'leave';
    }

    public function compile(Department $department, int $year, int $month, string $cycleId): array
    {
        $staff = DirectStaff::of($department, $year, $month)->keyBy('id');
        $first = CarbonImmutable::parse(sprintf('%04d-%02d-01', $year, $month));

        $days = LeaveRequestDay::query()
            ->with('leaveType')
            ->whereIn('employee_id', $staff->keys()->all())
            ->where('is_active', true)
            ->whereDate('date', '>=', $first->toDateString())
            ->whereDate('date', '<=', $first->endOfMonth()->toDateString())
            ->whereHas('request', fn ($q) => $q->whereIn('status', [LeaveRequestStatus::Approved, LeaveRequestStatus::Completed]))
            ->get();

        /** @var array<string, array<string, float>> $byEmployee */
        $byEmployee = [];
        /** @var array<string, array{type: array<string, mixed>, amount: float}> $totals */
        $totals = [];

        foreach ($days as $day) {
            $type = $day->leaveType;

            if (! $type instanceof LeaveType) {
                continue;
            }

            $byEmployee[$day->employee_id][$type->id] = ($byEmployee[$day->employee_id][$type->id] ?? 0.0) + $day->amount;
            $totals[$type->id] ??= ['type' => $this->type($type), 'amount' => 0.0];
            $totals[$type->id]['amount'] += $day->amount;
        }

        $rows = [];

        foreach ($byEmployee as $employeeId => $amounts) {
            $employee = $staff->get($employeeId);
            $rows[] = [
                'employee' => ['id' => $employeeId, 'employee_number' => $employee?->employee_number, 'name_ar' => $employee?->full_name_ar, 'name_en' => $employee?->full_name_en],
                'by_type' => array_map(fn (string $typeId, float $amount): array => ['leave_type_id' => $typeId, 'amount' => round($amount, 2)], array_keys($amounts), $amounts),
            ];
        }

        return [
            'employees' => $rows,
            'totals' => array_values(array_map(fn (array $t): array => [...$t['type'], 'amount' => round($t['amount'], 2)], $totals)),
        ];
    }

    /** @return array<string, mixed> */
    private function type(LeaveType $type): array
    {
        return ['leave_type_id' => $type->id, 'code' => $type->code, 'name_ar' => $type->name_ar, 'name_en' => $type->name_en, 'unit' => $type->unit->value];
    }
}
