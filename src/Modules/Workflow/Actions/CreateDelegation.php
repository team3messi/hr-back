<?php

declare(strict_types=1);

namespace Modules\Workflow\Actions;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\OwnRecordGuard;
use Modules\Workflow\Events\DelegationCreated;
use Modules\Workflow\Models\Delegation;
use Modules\Workflow\Services\ApproverResolver;

/**
 * A department manager delegates their approval steps to one employee for a date range (R18, E9). The
 * delegator must currently manage a department; one delegation per delegator at a time (no overlapping
 * non-revoked ranges), checked under a lock on the delegator.
 */
final readonly class CreateDelegation
{
    public function __construct(private AuditLogger $audit) {}

    public function handle(User $actor, Employee $delegator, Employee $delegate, CarbonInterface $startsOn, CarbonInterface $endsOn, ?string $reason): Delegation
    {
        // G-27 / H-04: nobody makes THEMSELVES another manager's delegate (canonical ids, G-47).
        if (! OwnRecordGuard::isOwn($actor, $delegator->id) && OwnRecordGuard::isOwn($actor, $delegate->id)) {
            throw ValidationException::withMessages(['delegate_employee_id' => __('workflow.delegate_self')]);
        }

        // V29: the CEO and the Deputy CEO are never in the approval paths, so never a delegate.
        if (ApproverResolver::isExecutive($delegate)) {
            throw ValidationException::withMessages(['delegate_employee_id' => __('workflow.delegate_executive')]);
        }

        return DB::transaction(function () use ($actor, $delegator, $delegate, $startsOn, $endsOn, $reason): Delegation {
            Employee::query()->whereKey($delegator->id)->lockForUpdate()->first();

            if (! $delegator->managedDepartments()->exists()) {
                throw ValidationException::withMessages(['delegator_employee_id' => __('workflow.delegator_not_manager')]);
            }

            $overlaps = Delegation::query()
                ->where('delegator_employee_id', $delegator->id)
                ->whereNull('revoked_at')
                ->whereDate('starts_on', '<=', $endsOn->toDateString())
                ->whereDate('ends_on', '>=', $startsOn->toDateString())
                ->exists();

            if ($overlaps) {
                throw ValidationException::withMessages(['starts_on' => __('workflow.delegation_overlap')]);
            }

            $delegation = Delegation::query()->create([
                'delegator_employee_id' => $delegator->id,
                'delegate_employee_id' => $delegate->id,
                'starts_on' => $startsOn->toDateString(),
                'ends_on' => $endsOn->toDateString(),
                'reason' => $reason,
                'created_by_user_id' => $actor->id,
            ]);

            $this->audit->record(AuditAction::DelegationCreated, $delegation, new: [
                'delegator_employee_id' => $delegator->id,
                'delegate_employee_id' => $delegate->id,
                'starts_on' => $startsOn->toDateString(),
                'ends_on' => $endsOn->toDateString(),
                'reason' => $reason,
            ], actorUserId: $actor->id);
            DelegationCreated::dispatch($delegation->id, $actor->id);

            return $delegation->load(['delegator', 'delegate', 'createdBy', 'revokedBy']);
        });
    }
}
