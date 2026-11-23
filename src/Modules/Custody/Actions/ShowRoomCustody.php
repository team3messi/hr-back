<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Illuminate\Database\Eloquent\Collection;
use Modules\Custody\Enums\CustodyStatus;
use Modules\Custody\Enums\HolderType;
use Modules\Custody\Models\CustodyRecord;
use Modules\Custody\Models\Room;
use Modules\Employees\Models\Employee;

/**
 * R3 / R8: what a room holds: its open department custody (the lines the responsible counts) and, read-only and apart,
 * the open personal custody of the employees whose room it is.
 */
final readonly class ShowRoomCustody
{
    /** @return array{lines: Collection<int, CustodyRecord>, personal: Collection<int, CustodyRecord>} */
    public function handle(Room $room): array
    {
        $lines = CustodyRecord::query()->where('room_id', $room->id)->where('status', CustodyStatus::Open)
            ->with(['item', 'unit', 'handoverLine.handover'])->withSum('returns', 'quantity')->withSum(['writeOffs' => fn ($q) => $q->whereNull('custody_return_id')], 'quantity')
            ->orderBy('opened_at')->orderBy('id')->get();

        $personal = CustodyRecord::query()->where('holder_type', HolderType::Employee)->where('status', CustodyStatus::Open)
            ->whereIn('holder_employee_id', Employee::query()->select('id')->where('room_id', $room->id))
            ->with(['item', 'unit', 'holderEmployee'])->withSum('returns', 'quantity')->withSum(['writeOffs' => fn ($q) => $q->whereNull('custody_return_id')], 'quantity')
            ->orderBy('holder_employee_id')->orderBy('opened_at')->orderBy('id')->get();

        return ['lines' => $lines, 'personal' => $personal];
    }
}
