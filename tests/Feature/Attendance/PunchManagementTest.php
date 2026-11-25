<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Modules\Attendance\Events\PunchesRecorded;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Identity\Enums\Role;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;

require_once __DIR__.'/CorrectionHelpers.php';

beforeEach(function () {
    $this->w = attendanceCorrectionWorld(); // today: Tue 2026-11-24 18:00
});

describe('POST attendance/punches', function () {
    it('lets HR add a manual punch with a reason (audited, recalculated)', function () {
        Event::fake([PunchesRecorded::class]);
        actingAsUser($this->w->hr);

        $response = $this->postJson('/api/v1/attendance/punches', [
            'employee_id' => $this->w->employee->employee_id, 'punched_at' => '2026-11-23 08:05', 'reason' => 'عطل الجهاز',
        ])->assertCreated()
            ->assertJsonPath('data.source', 'manual')
            ->assertJsonPath('data.punched_at', '2026-11-23T08:05:00+03:00')
            ->assertJsonPath('data.reason', 'عطل الجهاز')
            ->assertJsonPath('data.created_by_user_id', $this->w->hr->id)
            ->assertJsonPath('data.is_voided', false);

        expect(AuditLog::query()->where('action', AuditAction::Created)->where('subject_id', $response->json('data.id'))->exists())->toBeTrue();
        Event::assertDispatched(PunchesRecorded::class, fn (PunchesRecorded $e) => $e->employeeId === $this->w->employee->employee_id
            && in_array('2026-11-23', $e->dates, true) && in_array('2026-11-22', $e->dates, true));
    });

    it('works for a terminated employee too', function () {
        $this->w->employee->employee->update(['status' => 'terminated', 'terminated_at' => '2026-11-23']);
        actingAsUser($this->w->hr);

        $this->postJson('/api/v1/attendance/punches', ['employee_id' => $this->w->employee->employee_id, 'punched_at' => '2026-11-22 08:00', 'reason' => 'سجل قديم'])->assertCreated();
    });

    it('validates the payload', function (array $payload, string $error) {
        actingAsUser($this->w->hr);

        $this->postJson('/api/v1/attendance/punches', ['employee_id' => $this->w->employee->employee_id, 'punched_at' => '2026-11-23 08:00', 'reason' => 'x', ...$payload])
            ->assertUnprocessable()->assertJsonValidationErrors($error);
    })->with([
        'in the future' => [['punched_at' => '2026-11-24 19:00'], 'punched_at'],
        'bad format' => [['punched_at' => '23/11/2026 08:00'], 'punched_at'],
        'missing reason' => [['reason' => ''], 'reason'],
        'unknown employee' => [['employee_id' => '0195f3b0-0000-7000-8000-000000000000'], 'employee_id'],
    ]);

    it('is forbidden (before validation) without attendance.manage', function (string $who) {
        actingAsUser(match ($who) {
            'employee' => $this->w->employee,
            'manager' => $this->w->manager,
            'storekeeper' => userWithRoleList(Role::Storekeeper),
            'ceo' => userWithRoleList(Role::Ceo),
        });

        $this->postJson('/api/v1/attendance/punches', [])->assertForbidden();
    })->with(['employee', 'manager', 'storekeeper', 'ceo']);

    it('requires authentication', function () {
        $this->postJson('/api/v1/attendance/punches', [])->assertUnauthorized();
    });
});

describe('PATCH attendance/punches/{id}', function () {
    it('voids the old punch and adds a new manual one (history kept)', function () {
        $original = makePunch($this->w->employee, '2026-11-23 09:40:00');
        actingAsUser($this->w->hr);

        $newId = $this->patchJson("/api/v1/attendance/punches/{$original->id}", ['punched_at' => '2026-11-23 08:40', 'reason' => 'خطأ في ساعة الجهاز'])
            ->assertCreated()
            ->assertJsonPath('data.source', 'manual')
            ->assertJsonPath('data.punched_at', '2026-11-23T08:40:00+03:00')
            ->json('data.id');

        expect($newId)->not->toBe($original->id)
            ->and($original->refresh()->voided_at)->not->toBeNull()
            ->and($original->void_reason)->toBe('خطأ في ساعة الجهاز')
            ->and($original->voided_by_user_id)->toBe($this->w->hr->id)
            ->and(AttendancePunch::query()->count())->toBe(2);
    });

    it('refuses a voided punch', function () {
        $punch = makePunch($this->w->employee, '2026-11-23 08:00:00', ['voided_at' => now(), 'void_reason' => 'x']);
        actingAsUser($this->w->hr);

        $this->patchJson("/api/v1/attendance/punches/{$punch->id}", ['punched_at' => '2026-11-23 08:10', 'reason' => 'y'])
            ->assertUnprocessable()->assertJsonValidationErrors('punch');
        expect(AttendancePunch::query()->count())->toBe(1);
    });

    it('is forbidden without attendance.manage', function () {
        $punch = makePunch($this->w->employee, '2026-11-23 08:00:00');
        actingAsUser($this->w->manager);

        $this->patchJson("/api/v1/attendance/punches/{$punch->id}", [])->assertForbidden();
    });
});

describe('POST attendance/punches/{id}/void', function () {
    it('voids a punch with a reason; it stays visible', function () {
        $punch = makePunch($this->w->employee, '2026-11-23 08:00:00');
        actingAsUser($this->w->hr);

        $this->postJson("/api/v1/attendance/punches/{$punch->id}/void", ['reason' => 'بصمة مكررة'])
            ->assertOk()
            ->assertJsonPath('data.is_voided', true)
            ->assertJsonPath('data.void_reason', 'بصمة مكررة');

        expect(AttendancePunch::query()->find($punch->id))->not->toBeNull()
            ->and(AuditLog::query()->where('action', AuditAction::Updated)->where('subject_id', $punch->id)->exists())->toBeTrue();

        $this->postJson("/api/v1/attendance/punches/{$punch->id}/void", ['reason' => 'مرة أخرى'])->assertUnprocessable()->assertJsonValidationErrors('punch');
    });

    it('refuses an unmatched punch (it belongs to the linking flow)', function () {
        $punch = AttendancePunch::factory()->unmatched('999')->create();
        actingAsUser($this->w->hr);

        $this->postJson("/api/v1/attendance/punches/{$punch->id}/void", ['reason' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('punch');
    });

    it('requires a reason and attendance.manage', function () {
        $punch = makePunch($this->w->employee, '2026-11-23 08:00:00');

        actingAsUser($this->w->hr);
        $this->postJson("/api/v1/attendance/punches/{$punch->id}/void", [])->assertUnprocessable()->assertJsonValidationErrors('reason');

        actingAsUser($this->w->employee);
        $this->postJson("/api/v1/attendance/punches/{$punch->id}/void", ['reason' => 'x'])->assertForbidden();
    });
});
