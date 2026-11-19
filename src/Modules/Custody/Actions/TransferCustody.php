<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Custody\Enums\CustodyStatus;
use Modules\Custody\Enums\HolderType;
use Modules\Custody\Models\CustodyRecord;
use Modules\Custody\Models\DepartmentCustodyFollower;
use Modules\Custody\Services\CustodyRecords;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Store\Models\Handover;
use Modules\Store\Services\Decimal;
use Modules\Store\Services\HandoverService;
use Modules\Workflow\Services\ApproverResolver;

/**
 * The storekeeper transfers a whole open custody to another employee or department (K8): the old record closes as
 * `transferred` and the Store records a NEW numbered handover for the new holder (no stock movement), which the new
 * holder acknowledges. Partly returned / written-off records cannot be transferred (return the rest first).
 * For a department, the receiver is its follow-up person or its manager.
 */
final readonly class TransferCustody
{
    public function __construct(
        private CustodyRecords $records,
        private HandoverService $handovers,
        private ApproverResolver $resolver,
    ) {}

    public function handle(CustodyRecord $record, HolderType $toType, string $toId, ?string $receivedByEmployeeId, User $storekeeper, ?string $notes): Handover
    {
        return DB::transaction(function () use ($record, $toType, $toId, $receivedByEmployeeId, $storekeeper, $notes): Handover {
            $locked = $this->records->lockOpen($record);

            if (Decimal::cmp($this->records->openQuantity($locked), CustodyRecords::decimal($locked->quantity)) !== 0) {
                throw ValidationException::withMessages(['custody' => __('custody.transfer_partial')]);
            }

            $sameHolder = $locked->holder_type === $toType
                && ($toType === HolderType::Employee ? $locked->holder_employee_id : $locked->holder_department_id) === $toId;

            if ($sameHolder) {
                throw ValidationException::withMessages(['to_id' => __('custody.transfer_same_holder')]);
            }

            $receiver = $this->receiver($toType, $toId, $receivedByEmployeeId);

            $this->records->close($locked, CustodyStatus::Transferred, $storekeeper, $notes);

            return $this->handovers->transfer($locked, $toType->value, $toId, $receiver, $storekeeper, $notes);
        });
    }

    /** The employee who physically receives: the employee themself, or the department's follow-up person / manager. */
    private function receiver(HolderType $toType, string $toId, ?string $receivedByEmployeeId): string
    {
        if ($toType === HolderType::Employee) {
            $employee = Employee::query()->find($toId);

            if (! $employee instanceof Employee || ! $employee->isActive()) {
                throw ValidationException::withMessages(['to_id' => __('custody.holder_inactive')]);
            }

            return $employee->id;
        }

        $department = Department::query()->find($toId);

        if (! $department instanceof Department || ! $department->is_active) {
            throw ValidationException::withMessages(['to_id' => __('custody.holder_inactive')]);
        }

        $follower = DepartmentCustodyFollower::query()->with('employee.user')->where('department_id', $department->id)->first();
        $manager = $department->manager;
        $usable = fn (?Employee $e): ?string => $e instanceof Employee && $this->resolver->isUsable($e) ? $e->id : null;

        // An inactive follow-up person (e.g. terminated) or manager can never acknowledge: skipped.
        $allowed = array_values(array_filter([$usable($follower?->employee), $usable($manager)], is_string(...)));

        $receiver = $receivedByEmployeeId ?? ($allowed[0] ?? null);

        if ($receiver === null || ! in_array($receiver, $allowed, true)) {
            throw ValidationException::withMessages(['received_by_employee_id' => __('custody.receiver_not_allowed')]);
        }

        return $receiver;
    }
}
