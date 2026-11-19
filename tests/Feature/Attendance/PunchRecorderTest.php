<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Modules\Attendance\Enums\PunchSource;
use Modules\Attendance\Events\PunchesRecorded;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Attendance\Services\PunchRecorder;
use Modules\Employees\Models\Employee;

it('stores machine punches, matches employees by fingerprint ID, ignores duplicates and keeps unknown IDs unmatched', function () {
    Event::fake([PunchesRecorded::class]);
    $employee = Employee::factory()->create(['fingerprint_id' => '1001']);
    $at = CarbonImmutable::parse('2026-11-22 08:03:00');

    $punches = [
        ['fingerprint_id' => '1001', 'punched_at' => $at],
        ['fingerprint_id' => '1001', 'punched_at' => $at],                       // duplicate in the same batch
        ['fingerprint_id' => '1001', 'punched_at' => $at->setTime(16, 1)],
        ['fingerprint_id' => '9999', 'punched_at' => $at->setTime(8, 30)],       // nobody has this ID
    ];

    $counts = app(PunchRecorder::class)->recordFromMachine($punches, PunchSource::Device);

    expect($counts)->toBe(['inserted' => 3, 'duplicate' => 1, 'unmatched' => 1])
        ->and(AttendancePunch::query()->where('employee_id', $employee->id)->count())->toBe(2)
        ->and(AttendancePunch::query()->unmatched()->sole()->fingerprint_id)->toBe('9999');

    // Re-sending the same punches (device retry / re-import) changes nothing.
    expect(app(PunchRecorder::class)->recordFromMachine($punches, PunchSource::Import))
        ->toBe(['inserted' => 0, 'duplicate' => 4, 'unmatched' => 0]);

    Event::assertDispatched(PunchesRecorded::class, fn (PunchesRecorded $e) => $e->employeeId === $employee->id && $e->dates === ['2026-11-22']);
    Event::assertDispatchedTimes(PunchesRecorded::class, 1);
});
