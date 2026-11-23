<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Modules\Custody\Enums\CustodyStatus;
use Modules\Custody\Enums\HolderType;
use Modules\Custody\Models\CustodyRecord;

/** An employee's personal custody or a department's shared custody (open by default), newest first. */
final class ListHolderCustody
{
    /** @return LengthAwarePaginator<int, CustodyRecord> */
    public function handle(HolderType $type, string $holderId, ?CustodyStatus $status, int $perPage): LengthAwarePaginator
    {
        return CustodyRecord::query()
            ->with(['item', 'unit', 'handoverLine.handover.handedOverBy'])
            ->withSum('returns', 'quantity')
            ->withSum(['writeOffs' => fn ($q) => $q->whereNull('custody_return_id')], 'quantity')
            ->where('holder_type', $type)
            ->where($type === HolderType::Employee ? 'holder_employee_id' : 'holder_department_id', $holderId)
            ->when($status !== null, fn (Builder $q) => $q->where('status', $status))
            ->orderByDesc('opened_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }
}
