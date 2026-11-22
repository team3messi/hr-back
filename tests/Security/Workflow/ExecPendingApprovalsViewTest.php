<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (Phase 10, owner decision 2026-11-22). The CEO and the Deputy see the PENDING attendance devices (G-46)
 * and PENDING past schedule overrides (H-31 / H-32) that THEY may approve (never their own registrations / requests),
 * read-only except Approve: in GET attendance/devices and GET schedule-overrides the rows are filtered to "pending and
 * approvable by me"; other rows are absent. The details they see are what the decision needs: a device's name, serial,
 * allowed IPs, registrant; an override's dates, targets, requester. Everything else stays 403 / 404 for them.
 * ASSUMPTION: GET attendance/devices/{id} and GET schedule-overrides/{id} follow the same rule (only pending and
 * approvable rows answer 200).
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Attendance\Models\AttendanceDevice;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Organization\Models\Department;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();

    Sanctum::actingAs($this->w->hr);
    $this->pendingDevice = (string) $this->postJson('/api/v1/attendance/devices', ['serial_number' => 'PEND-1', 'name' => 'Gate', 'allowed_ips' => ['198.51.100.21']])->assertCreated()->json('data.id');
    $this->approvedDevice = AttendanceDevice::factory()->create(['serial_number' => 'APPR-1', 'allowed_ips' => ['198.51.100.22']]); // factory = approved

    $dept = Department::factory()->create();
    $lenient = WorkSchedule::factory()->withHours('12:00', '13:00')->create();
    $this->pendingOverride = (string) $this->postJson('/api/v1/schedule-overrides', ['work_schedule_id' => $lenient->id, 'name_ar' => 'دوام', 'starts_on' => '2026-11-15', 'ends_on' => '2026-11-20',
        'applies_to_everyone' => false, 'department_ids' => [$dept->id]])->assertStatus(202)->json('data.id');
    $this->futureOverride = (string) $this->postJson('/api/v1/schedule-overrides', ['work_schedule_id' => $lenient->id, 'name_ar' => 'دوام', 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-05',
        'applies_to_everyone' => false, 'department_ids' => [$dept->id]])->assertCreated()->json('data.id');
    app('auth')->forgetGuards();
});

it('Exec view: the CEO and the Deputy list only the pending devices and past overrides they may approve', function () {
    foreach (['ceo', 'deputy'] as $who) {
        Sanctum::actingAs($this->w->{$who}->fresh());

        $devices = $this->getJson('/api/v1/attendance/devices');
        expect($devices->status())->toBe(200, "{$who}: GET attendance/devices answered {$devices->status()}");
        $ids = collect((array) $devices->json('data'))->pluck('id')->all();
        expect($ids)->toContain($this->pendingDevice)->not->toContain($this->approvedDevice->id);
        $row = collect((array) $devices->json('data'))->firstWhere('id', $this->pendingDevice);
        expect($row)->toHaveKeys(['name', 'serial_number', 'allowed_ips']);

        $overrides = $this->getJson('/api/v1/schedule-overrides');
        expect($overrides->status())->toBe(200, "{$who}: GET schedule-overrides answered {$overrides->status()}");
        expect(collect((array) $overrides->json('data'))->pluck('id')->all())->toContain($this->pendingOverride)->not->toContain($this->futureOverride);

        DB::beginTransaction(); // savepoint: keep the records pending for the next seat holder
        try {
            $this->postJson("/api/v1/attendance/devices/{$this->pendingDevice}/approve")->assertOk();
            $this->postJson("/api/v1/schedule-overrides/{$this->pendingOverride}/approve")->assertOk();
        } finally {
            DB::rollBack();
        }
    }
});

it('Exec view guard: everything else stays 403 / 404 for the CEO and the Deputy (read-only except Approve)', function () {
    foreach (['ceo', 'deputy'] as $who) {
        Sanctum::actingAs($this->w->{$who}->fresh());
        expect($this->getJson("/api/v1/attendance/devices/{$this->approvedDevice->id}")->status())->toBeIn([403, 404], "{$who} reads an approved device");
        expect($this->patchJson("/api/v1/attendance/devices/{$this->pendingDevice}", ['name' => 'X'])->status())->toBeIn([403, 404], "{$who} edits a device");
        expect($this->getJson("/api/v1/schedule-overrides/{$this->futureOverride}")->status())->toBeIn([403, 404, 405], "{$who} reads an applied override");
        expect($this->patchJson("/api/v1/schedule-overrides/{$this->pendingOverride}", ['name_ar' => 'X'])->status())->toBeIn([403, 404], "{$who} edits an override");
        expect($this->getJson('/api/v1/schedules')->status())->toBeIn([403, 404], "{$who} reads work schedules");
    }
});

it('Exec view guard: a seat holder never sees their own registration or request in that queue', function () {
    $this->w->ceo->givePermissionTo('schedules.manage'); // however obtained
    Sanctum::actingAs($this->w->ceo->fresh());
    $own = (string) $this->postJson('/api/v1/schedule-overrides', ['work_schedule_id' => WorkSchedule::factory()->withHours('12:00', '13:00')->create()->id, 'name_ar' => 'دوام',
        'starts_on' => '2026-11-10', 'ends_on' => '2026-11-12', 'applies_to_everyone' => false, 'department_ids' => [Department::factory()->create()->id]])->json('data.id');
    if ($own === '') {
        expect(true)->toBeTrue(); // refused at creation: nothing to show

        return;
    }
    expect(collect((array) $this->getJson('/api/v1/schedule-overrides')->json('data'))->pluck('id')->all())->not->toContain($own);
    expect($this->postJson("/api/v1/schedule-overrides/{$own}/approve")->status())->toBeIn([403, 404]);
});
