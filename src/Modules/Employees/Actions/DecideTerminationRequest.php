<?php

declare(strict_types=1);

namespace Modules\Employees\Actions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Employees\Enums\TerminationRequestStatus;
use Modules\Employees\Events\TerminationRequestDecided;
use Modules\Employees\Models\EmployeeTerminationRequest;
use Modules\Identity\Models\User;
use Modules\Identity\Services\AccountAuthority;

/**
 * V19: the CEO or the Deputy CEO approves or rejects a protected employee's termination (AccountAuthority: the CEO's
 * own → the Deputy; the Deputy's → the CEO; hr / system_admin → either; never the subject). Approval runs the real
 * TerminateEmployee (which closes the account and revokes EVERYTHING: tokens, refresh tokens, remember token,
 * sessions). The request row is locked, so a double approval can't run twice. The requester is notified.
 */
final readonly class DecideTerminationRequest
{
    public function __construct(private TerminateEmployee $terminate) {}

    public function approve(EmployeeTerminationRequest $request, User $decider, ?string $note): EmployeeTerminationRequest
    {
        return $this->handle($request, $decider, $note, approve: true);
    }

    public function reject(EmployeeTerminationRequest $request, User $decider, string $note): EmployeeTerminationRequest
    {
        return $this->handle($request, $decider, $note, approve: false);
    }

    public function handle(EmployeeTerminationRequest $request, User $decider, ?string $note, bool $approve): EmployeeTerminationRequest
    {
        return DB::transaction(function () use ($request, $decider, $note, $approve): EmployeeTerminationRequest {
            $locked = EmployeeTerminationRequest::query()->with('employee.user')->lockForUpdate()->findOrFail($request->id);

            if ($locked->status !== TerminationRequestStatus::Pending) {
                throw ValidationException::withMessages(['request' => __('employees.termination_request_not_pending')]);
            }

            if (! self::mayDecide($decider, $locked)) {
                throw new AuthorizationException(__('employees.termination_request_not_yours'));
            }

            if ($approve) {
                $this->terminate->handle($locked->employee, $locked->terminated_at->toDateString(), $locked->termination_reason, $decider);
            }

            $locked->update([
                'status' => $approve ? TerminationRequestStatus::Approved : TerminationRequestStatus::Rejected,
                'decided_by_user_id' => $decider->id,
                'decided_at' => now(),
                'decision_note' => $note,
            ]);

            TerminationRequestDecided::dispatch($locked->id);

            return $locked;
        });
    }

    /** Who may decide: V7 on the employee's account (never the subject); an employee without an account → CEO / Deputy. */
    public static function mayDecide(User $decider, EmployeeTerminationRequest $request): bool
    {
        $account = $request->employee->user;

        if ($decider->employee_id !== null && $decider->employee_id === $request->employee_id) {
            return false;
        }

        return $account instanceof User
            ? AccountAuthority::may($decider, $account)
            : $decider->is_active && $decider->hasRole(['ceo', 'deputy_ceo']);
    }
}
