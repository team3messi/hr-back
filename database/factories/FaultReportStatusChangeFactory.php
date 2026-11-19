<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Requests\Enums\FaultStatus;
use Modules\Requests\Models\FaultReport;
use Modules\Requests\Models\FaultReportStatusChange;

/**
 * @extends Factory<FaultReportStatusChange>
 */
class FaultReportStatusChangeFactory extends Factory
{
    protected $model = FaultReportStatusChange::class;

    public function definition(): array
    {
        return [
            'fault_report_id' => FaultReport::factory(),
            'from_status' => null,
            'to_status' => FaultStatus::Open,
            'note' => null,
            'changed_by_user_id' => null,
            'occurred_at' => now(),
        ];
    }
}
