<?php

declare(strict_types=1);

namespace Modules\Employees\Actions;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Employees\Enums\TerminationRequestStatus;
use Modules\Employees\Events\TerminationRequested;
use Modules\Employees\Models\Employee;
use Modules\Employees\Models\EmployeeTerminationRequest;
use Modules\Identity\Models\User;

/**
 * V19: HR prepares the termination of a protected account holder; it waits for the CEO / Deputy CEO. One pending
 * request per employee (partial unique index + a locked check). The CEO and the Deputy CEO are notified.
 */
final class SubmitTerminationRequest
{
    public function handle(Employee $employee, string $terminatedAt, string $reason, User $requester): EmployeeTerminationRequest
    {
        return DB::transaction(function () use ($employee, $terminatedAt, $reason, $requester): EmployeeTerminationRequest {
            $employee = Employee::query()->whereKey($employee->id)->lockForUpdate()->firstOrFail();

            if (! $employee->isActive()) {
                throw ValidationException::withMessages(['employee' => __('employees.already_terminated')]);
            }

            if ($employee->hire_date->gt(Carbon::parse($terminatedAt))) {
                throw ValidationException::withMessages(['terminated_at' => __('employees.terminated_at_too_early', ['date' => $employee->hire_date->toDateString()])]);
            }

            if (EmployeeTerminationRequest::query()->where('employee_id', $employee->id)->where('status', TerminationRequestStatus::Pending)->exists()) {
                throw ValidationException::withMessages(['employee' => __('employees.termination_request_pending')]);
            }

            $request = EmployeeTerminationRequest::query()->create([
                'employee_id' => $employee->id,
                'terminated_at' => $terminatedAt,
                'termination_reason' => $reason,
                'requested_by_user_id' => $requester->id,
                'status' => TerminationRequestStatus::Pending,
            ]);

            TerminationRequested::dispatch($request->id);

            return $request;
        });
    }
}
