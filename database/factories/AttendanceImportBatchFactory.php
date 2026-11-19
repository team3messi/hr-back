<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Attendance\Models\AttendanceImportBatch;

/**
 * @extends Factory<AttendanceImportBatch>
 */
class AttendanceImportBatchFactory extends Factory
{
    protected $model = AttendanceImportBatch::class;

    public function definition(): array
    {
        return [
            'file_name' => 'attlog.dat',
            'format' => 'attlog',
            'rows_total' => 0,
            'rows_imported' => 0,
            'rows_duplicate' => 0,
            'rows_unmatched' => 0,
            'rows_invalid' => 0,
            'imported_by_user_id' => null,
        ];
    }
}
