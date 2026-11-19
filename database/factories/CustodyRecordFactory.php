<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Custody\Enums\CustodyStatus;
use Modules\Custody\Enums\HolderType;
use Modules\Custody\Models\CustodyRecord;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;
use Modules\Store\Models\HandoverLine;

/**
 * An open personal custody record of a handover line (the line's item and quantity).
 *
 * @extends Factory<CustodyRecord>
 */
class CustodyRecordFactory extends Factory
{
    protected $model = CustodyRecord::class;

    public function definition(): array
    {
        return [
            'handover_line_id' => HandoverLine::factory(),
            'item_id' => fn (array $a): string => HandoverLine::query()->whereKey($a['handover_line_id'])->firstOrFail()->item_id,
            'unit_id' => fn (array $a): ?string => HandoverLine::query()->whereKey($a['handover_line_id'])->firstOrFail()->unit_id,
            'quantity' => fn (array $a): string => (string) HandoverLine::query()->whereKey($a['handover_line_id'])->firstOrFail()->quantity,
            'holder_type' => HolderType::Employee,
            'holder_employee_id' => Employee::factory(),
            'holder_department_id' => null,
            'status' => CustodyStatus::Open,
            'opened_at' => now(),
            'closed_at' => null,
            'closed_by_user_id' => null,
            'close_reason' => null,
        ];
    }

    public function heldBy(Employee $employee): static
    {
        return $this->state(fn (): array => [
            'holder_type' => HolderType::Employee, 'holder_employee_id' => $employee->id, 'holder_department_id' => null,
        ]);
    }

    public function sharedBy(Department $department): static
    {
        return $this->state(fn (): array => [
            'holder_type' => HolderType::Department, 'holder_employee_id' => null, 'holder_department_id' => $department->id,
        ]);
    }

    public function closed(CustodyStatus $status = CustodyStatus::Returned): static
    {
        return $this->state(fn (): array => ['status' => $status, 'closed_at' => now(), 'close_reason' => 'test']);
    }
}
