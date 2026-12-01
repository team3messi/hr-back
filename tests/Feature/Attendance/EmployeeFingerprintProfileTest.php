<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Attendance\Events\PunchesRecorded;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Employees\Models\Employee;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;

require_once __DIR__.'/../Calendar/helpers.php';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
});

describe('fingerprint ID set on the employee profile', function () {
    it('applies the unmatched punches when an employee is created with the ID', function () {
        Event::fake([PunchesRecorded::class]);
        $punch = AttendancePunch::factory()->unmatched('55')->at('2026-11-20 08:00:00')->create();
        $voided = AttendancePunch::factory()->unmatched('55')->at('2026-11-21 08:00:00')->voided()->create();

        $employee = Employee::factory()->create(['fingerprint_id' => '0055']);

        expect($punch->refresh()->employee_id)->toBe($employee->id)
            ->and($voided->refresh()->employee_id)->toBeNull()
            ->and(AuditLog::query()->where('subject_id', $punch->id)->where('action', AuditAction::Updated)->sole()->new_values)
            ->toBe(['employee_id' => $employee->id]);

        Event::assertDispatched(PunchesRecorded::class, fn (PunchesRecorded $e) => $e->employeeId === $employee->id && $e->dates === ['2026-11-20']);
    });

    it('applies the unmatched punches when the ID is set or changed on update, only after commit', function () {
        Event::fake([PunchesRecorded::class]);
        $employee = Employee::factory()->create(['fingerprint_id' => null]);
        $first = AttendancePunch::factory()->unmatched('61')->create();
        $second = AttendancePunch::factory()->unmatched('62')->create();

        DB::transaction(function () use ($employee, $first) {
            $employee->update(['fingerprint_id' => '61']);
            expect($first->refresh()->employee_id)->toBeNull(); // not before commit
        });
        expect($first->refresh()->employee_id)->toBe($employee->id);

        $employee->update(['fingerprint_id' => '62']);
        expect($second->refresh()->employee_id)->toBe($employee->id);

        Event::assertDispatchedTimes(PunchesRecorded::class, 2);
    });

    it('does nothing when other fields change or the ID is cleared', function () {
        Event::fake([PunchesRecorded::class]);
        $employee = Employee::factory()->create(['fingerprint_id' => '70']);
        $punch = AttendancePunch::factory()->unmatched('71')->create();

        $employee->update(['full_name_en' => 'Someone Else']);
        $employee->update(['fingerprint_id' => null]);

        expect($punch->refresh()->employee_id)->toBeNull();
        Event::assertNotDispatched(PunchesRecorded::class);
    });
});
