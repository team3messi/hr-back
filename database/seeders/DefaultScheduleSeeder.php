<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Calendar\Enums\AssignmentScope;
use Modules\Calendar\Models\ScheduleAssignment;
use Modules\Calendar\Models\WorkSchedule;

/**
 * Default company schedule (agreed): Saturday–Thursday, 08:00–16:00, assigned at company level.
 * Skipped if a company-level assignment already exists.
 */
class DefaultScheduleSeeder extends Seeder
{
    public function run(): void
    {
        if (ScheduleAssignment::query()->where('scope', AssignmentScope::Company)->exists()) {
            return;
        }

        $schedule = WorkSchedule::query()->create([
            'name_ar' => 'الدوام الرسمي',
            'name_en' => 'Standard hours',
            'is_active' => true,
        ]);

        // Hours apply from today, the same date as the company assignment below.
        $version = $schedule->versions()->create(['effective_from' => now()->toDateString()]);

        // Carbon: 6 = Saturday, 0 = Sunday ... 4 = Thursday. Friday (5) is the weekend.
        foreach ([6, 0, 1, 2, 3, 4] as $weekday) {
            $version->days()->create([
                'weekday' => $weekday,
                'starts_at' => '08:00',
                'ends_at' => '16:00',
                'crosses_midnight' => false,
            ]);
        }

        ScheduleAssignment::query()->create([
            'work_schedule_id' => $schedule->id,
            'scope' => AssignmentScope::Company,
            'effective_from' => now()->toDateString(),
        ]);
    }
}
