<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Modules\Custody\Enums\CustodyStatus;
use Modules\Custody\Enums\HolderType;
use Modules\Custody\Models\CustodyRecord;
use Modules\Employees\Enums\EmployeeStatus;

/** Every custody record (custody.view_all), newest first, with open quantities and holders. */
final class ListCustodyRecords
{
    /**
     * @param  array{status: CustodyStatus|null, holder_type: HolderType|null, employee_id: string|null, department_id: string|null, item_id: string|null, clearance: bool}  $filters
     * @return LengthAwarePaginator<int, CustodyRecord>
     */
    public function handle(array $filters, int $perPage): LengthAwarePaginator
    {
        return CustodyRecord::query()
            ->with(['item', 'unit', 'handoverLine.handover.handedOverBy', 'holderEmployee', 'holderDepartment'])
            ->withSum('returns', 'quantity')
            ->withSum(['writeOffs' => fn ($q) => $q->whereNull('custody_return_id')], 'quantity')
            ->when($filters['status'] !== null, fn (Builder $q) => $q->where('status', $filters['status']))
            ->when($filters['holder_type'] !== null, fn (Builder $q) => $q->where('holder_type', $filters['holder_type']))
            ->when($filters['employee_id'] !== null, fn (Builder $q) => $q->where('holder_employee_id', $filters['employee_id']))
            ->when($filters['department_id'] !== null, fn (Builder $q) => $q->where('holder_department_id', $filters['department_id']))
            ->when($filters['item_id'] !== null, fn (Builder $q) => $q->where('item_id', $filters['item_id']))
            ->when($filters['clearance'], fn (Builder $q) => $q->where('status', CustodyStatus::Open)
                ->where('holder_type', HolderType::Employee)
                ->whereHas('holderEmployee', fn (Builder $e) => $e->where('status', EmployeeStatus::Terminated->value)))
            ->orderByDesc('opened_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }
}
