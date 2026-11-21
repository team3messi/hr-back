<?php

declare(strict_types=1);

namespace Modules\Employees\Actions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Employees\Enums\TerminationRequestStatus;
use Modules\Employees\Models\EmployeeTerminationRequest;
use Modules\Identity\Models\User;

/** V19: the requester withdraws their pending termination request. */
final class CancelTerminationRequest
{
    public function handle(EmployeeTerminationRequest $request, User $requester): EmployeeTerminationRequest
    {
        return DB::transaction(function () use ($request, $requester): EmployeeTerminationRequest {
            $locked = EmployeeTerminationRequest::query()->lockForUpdate()->findOrFail($request->id);

            if ($locked->requested_by_user_id !== $requester->id) {
                throw new AuthorizationException;
            }

            if ($locked->status !== TerminationRequestStatus::Pending) {
                throw ValidationException::withMessages(['request' => __('employees.termination_request_not_pending')]);
            }

            $locked->update(['status' => TerminationRequestStatus::Cancelled]);

            return $locked;
        });
    }
}
