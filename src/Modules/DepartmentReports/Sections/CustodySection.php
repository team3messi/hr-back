<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Sections;

use Modules\Custody\Enums\CustodyStatus;
use Modules\Custody\Enums\HolderType;
use Modules\Custody\Models\CustodyRecord;
use Modules\Custody\Models\InventoryCount;
use Modules\DepartmentReports\Contracts\ReportSection;
use Modules\Organization\Models\Department;

/** The department's shared custody: open items (by item) and its latest inventory count (K7). */
final class CustodySection implements ReportSection
{
    public function key(): string
    {
        return 'custody';
    }

    public function compile(Department $department, int $year, int $month, string $cycleId): array
    {
        $records = CustodyRecord::query()
            ->with('item')
            ->where('holder_type', HolderType::Department)
            ->where('holder_department_id', $department->id)
            ->where('status', CustodyStatus::Open)
            ->get();

        $items = [];

        foreach ($records as $record) {
            $item = $record->item;
            $items[$item->id] ??= ['item_id' => $item->id, 'name_ar' => $item->name_ar, 'name_en' => $item->name_en, 'records' => 0];
            $items[$item->id]['records']++;
        }

        $count = InventoryCount::query()->where('department_id', $department->id)->orderByDesc('due_on')->first();

        return [
            'open_records' => $records->count(),
            'items' => array_values($items),
            'last_count' => $count === null ? null : [
                'id' => $count->id,
                'due_on' => $count->due_on->toDateString(),
                'status' => $count->status->value,
                'submitted_at' => $count->submitted_at?->toIso8601String(),
                'reviewed_at' => $count->reviewed_at?->toIso8601String(),
            ],
        ];
    }
}
