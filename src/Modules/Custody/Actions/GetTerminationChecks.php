<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Illuminate\Database\Eloquent\Collection;
use Modules\Custody\Enums\CustodyStatus;
use Modules\Custody\Enums\HolderType;
use Modules\Custody\Models\CustodyRecord;
use Modules\Employees\Models\Employee;

/** K9/ST4: the employee's OPEN personal custody, shown to HR before confirming a termination (a warning only). */
final class GetTerminationChecks
{
    /** @return Collection<int, CustodyRecord> */
    public function handle(Employee $employee): Collection
    {
        return CustodyRecord::query()
            ->with(['item', 'unit', 'handoverLine.handover.handedOverBy'])
            ->withSum('returns', 'quantity')
            ->withSum(['writeOffs' => fn ($q) => $q->whereNull('custody_return_id')], 'quantity')
            ->where('holder_type', HolderType::Employee)
            ->where('holder_employee_id', $employee->id)
            ->where('status', CustodyStatus::Open)
            ->orderBy('opened_at')
            ->get();
    }
}
