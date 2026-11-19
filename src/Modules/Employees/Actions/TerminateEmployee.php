<?php

declare(strict_types=1);

namespace Modules\Employees\Actions;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Events\EmployeeTerminated;
use Modules\Employees\Models\Employee;
use Modules\Identity\Services\AuthTokens;
use Modules\Organization\Models\Department;

/**
 * Terminates an employee: status terminated, job history closed on the termination date, login
 * account disabled and every session revoked (access tokens and refresh families). All data is kept.
 * EmployeeTerminated is dispatched after commit (E6).
 *
 * Blocked while the employee manages any department (P4): HR must assign a new manager first.
 */
final readonly class TerminateEmployee
{
    public function __construct(private AuthTokens $tokens) {}

    public function handle(Employee $employee, string $terminatedAt, string $reason): Employee
    {
        return DB::transaction(function () use ($employee, $terminatedAt, $reason): Employee {
            // Locks the employee row: serialized with concurrent edits and with a department getting this
            // employee as manager (which locks the same row), so the P4 check below is reliable.
            Employee::query()->whereKey($employee->id)->lockForUpdate()->first();
            $employee->refresh();

            return $this->terminate($employee, $terminatedAt, $reason);
        });
    }

    private function terminate(Employee $employee, string $terminatedAt, string $reason): Employee
    {
        if (! $employee->isActive()) {
            throw ValidationException::withMessages(['employee' => __('employees.already_terminated')]);
        }

        $managed = $employee->managedDepartments()->orderBy('code')->get();
        if ($managed->isNotEmpty()) {
            throw ValidationException::withMessages(['employee' => __('employees.manages_departments', [
                'departments' => $managed->map(fn (Department $d): string => "{$d->name} ({$d->code})")->implode(', '),
            ])]);
        }

        $date = Carbon::parse($terminatedAt)->startOfDay();
        $current = $employee->currentJobHistory();

        if ($date->lt($employee->hire_date) || ($current !== null && $date->lt($current->started_on))) {
            $earliest = $current !== null && $current->started_on->gt($employee->hire_date) ? $current->started_on : $employee->hire_date;

            throw ValidationException::withMessages([
                'terminated_at' => __('employees.terminated_at_too_early', ['date' => $earliest->toDateString()]),
            ]);
        }

        $employee->update([
            'status' => EmployeeStatus::Terminated,
            'terminated_at' => $date->toDateString(),
            'termination_reason' => $reason,
        ]);

        $current?->update(['ended_on' => $date->toDateString()]);

        $user = $employee->user;
        if ($user !== null) {
            $user->update(['is_active' => false]);
            // Every session: access tokens AND refresh-token families (not only the access tokens).
            $this->tokens->revokeAll($user);
        }

        // E6: other modules react once the termination is committed (Leave cancels pending / future leave).
        $employeeId = $employee->id;
        $day = $date->toDateString();
        DB::afterCommit(fn () => Event::dispatch(new EmployeeTerminated($employeeId, $day)));

        return $employee;
    }
}
