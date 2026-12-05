<?php

declare(strict_types=1);

namespace Modules\Employees\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Custody\Services\RoomAccess;
use Modules\Employees\Models\Employee;
use Modules\Employees\Services\FinancialAttributeFilter;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Performance\Services\PerformanceFlags;

/**
 * Employee profile. Financial attributes (Employee::FINANCIAL_ATTRIBUTES) are included for the employee
 * themself and for viewers with `employees.view_financial`; department managers never receive their staff's.
 *
 * @mixin Employee
 */
final class EmployeeResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $employee = $this->resource;
        $viewer = $request->user();
        $viewer = $viewer instanceof User ? $viewer : null;
        // Employee::FINANCIAL_ATTRIBUTES (= current_salary): the employee themself and `employees.view_financial` only.
        $financial = app(FinancialAttributeFilter::class)->canView($viewer, $employee->id);

        return [
            'id' => $employee->id,
            'employee_number' => $employee->employee_number,
            /** ID of the employee on the fingerprint device. */
            'fingerprint_id' => $employee->fingerprint_id,
            /** Full name in the request language (English if requested and filled, otherwise Arabic). */
            'name' => $employee->translatedName(),
            'full_name_ar' => $employee->full_name_ar,
            'full_name_en' => $employee->full_name_en,
            'gender' => $employee->gender,
            'date_of_birth' => $employee->date_of_birth?->toDateString(),
            'national_id_number' => $employee->national_id_number,
            'phone' => $employee->phone,
            'email' => $employee->email,
            'address' => $employee->address,
            /** Whether a photo exists; get it from `GET employees/{id}/photo`. */
            'has_photo' => $employee->photo_path !== null,
            'department_id' => $employee->department_id,
            /** @var array{id: string, code: string, name: string} */
            'department' => $this->whenLoaded('department', fn (): array => [
                'id' => $employee->department->id,
                'code' => $employee->department->code,
                'name' => $employee->department->name,
            ]),
            /**
             * R8 / R11: the employee's room ({id, name}, or null for none); the key is absent for viewers who may not see
             * that room (employees see nothing of rooms).
             *
             * @var array{id: string, name: string}|null
             */
            'room' => $this->when($employee->relationLoaded('room') && $this->mayViewRoom($viewer), fn (): ?array => $employee->room === null ? null : [
                'id' => $employee->room->id,
                'name' => $employee->room->name,
            ]),
            /**
             * V46: the performance indicator from the monthly evaluations (out of 10): `low` = the latest month averaged 7
             * or less, `repeated` = the month before did too. The key is absent unless you may see this employee's
             * evaluations (HR or their manager, never the employee themself); null = no indicator.
             *
             * @var array{level: 'low'|'repeated', latest_average: float}|null
             */
            'performance_flag' => $this->when($this->mayViewPerformance($viewer, $employee), fn (): ?array => $this->performanceFlag($employee)),
            'job_title_id' => $employee->job_title_id,
            /** @var array{id: string, name: string} */
            'job_title' => $this->whenLoaded('jobTitle', fn (): array => [
                'id' => $employee->jobTitle->id,
                'name' => $employee->jobTitle->name,
            ]),
            'hire_date' => $employee->hire_date->toDateString(),
            'employment_type' => $employee->employment_type->value,
            'status' => $employee->status,
            'terminated_at' => $employee->terminated_at?->toDateString(),
            /** Only for the employee themself and users with `employees.view_all` (not for department managers). */
            'termination_reason' => $this->when(
                $viewer !== null
                    && ($viewer->employee_id === $employee->id || $viewer->can(Permission::EmployeesViewAll->value)),
                $employee->termination_reason,
            ),
            'created_at' => $employee->created_at?->toIso8601String(),
            'updated_at' => $employee->updated_at?->toIso8601String(),
            /**
             * F6: the salary of the active contract (IQD string decimal, e.g. "1500000.00"), or null. OPTIONAL: present
             * only for the employee themself and HR (`employees.view_financial`), absent for every other viewer.
             *
             * @var string|null
             */
            'current_salary' => $this->when($financial, fn (): ?string => $employee->activeContract?->salary),
        ];
    }

    /** R11: the room (or that there is none) only for viewers who may see rooms: custody.view_all, or RoomAccess::mayView. */
    private function mayViewRoom(?User $viewer): bool
    {
        if (! $viewer instanceof User) {
            return false;
        }

        $room = $this->resource->room;

        return $room === null ? $viewer->can(Permission::CustodyViewAll->value) : app(RoomAccess::class)->mayView($viewer, $room);
    }

    private function mayViewPerformance(?User $viewer, Employee $employee): bool
    {
        return $viewer instanceof User && app(PerformanceFlags::class)->mayView($viewer, $employee);
    }

    /** @return array{level: string, latest_average: float}|null */
    private function performanceFlag(Employee $employee): ?array
    {
        $flag = app(PerformanceFlags::class)->flagOf($employee->id);

        return $flag === null ? null : ['level' => $flag['level'], 'latest_average' => $flag['latest_average']];
    }
}
