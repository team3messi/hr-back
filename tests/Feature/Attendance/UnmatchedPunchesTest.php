<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Attendance\Enums\PunchSource;
use Modules\Attendance\Events\PunchesRecorded;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Attendance\Services\PunchRecorder;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;

require_once __DIR__.'/../Calendar/helpers.php';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
});

/** Roles without attendance.manage. @return array<string, array{Role}> */
function unmatchedPunchNonManagerRoles(): array
{
    return [...plainRoles(), 'deputy_ceo' => [Role::DeputyCeo]];
}

describe('GET attendance/unmatched-punches', function () {
    it('groups unmatched, non-voided punches by fingerprint ID, most recently seen first', function () {
        AttendancePunch::factory()->unmatched('77')->at('2026-11-20 08:00:00')->create();
        AttendancePunch::factory()->unmatched('77')->at('2026-11-22 16:00:00')->create();
        AttendancePunch::factory()->unmatched('77')->at('2026-11-23 08:00:00')->voided()->create(); // voided: excluded
        AttendancePunch::factory()->unmatched('88')->at('2026-11-21 08:00:00')->create();
        AttendancePunch::factory()->at('2026-11-24 08:00:00')->create(['employee_id' => Employee::factory()->create(['fingerprint_id' => '99'])->id]);
        actingAsUser(userWithRoleList(Role::Hr));

        $this->getJson('/api/v1/attendance/unmatched-punches')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data', [
                ['fingerprint_id' => '77', 'punches_count' => 2, 'first_punched_at' => '2026-11-20T08:00:00+03:00', 'last_punched_at' => '2026-11-22T16:00:00+03:00'],
                ['fingerprint_id' => '88', 'punches_count' => 1, 'first_punched_at' => '2026-11-21T08:00:00+03:00', 'last_punched_at' => '2026-11-21T08:00:00+03:00'],
            ]);

        $this->getJson('/api/v1/attendance/unmatched-punches?per_page=1&page=2')
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.fingerprint_id', '88');
    });

    it('is forbidden without attendance.manage', function (Role $role) {
        actingAsUser(userWithRoleList($role));

        $this->getJson('/api/v1/attendance/unmatched-punches')->assertForbidden();
    })->with(unmatchedPunchNonManagerRoles());

    it('requires authentication', function () {
        $this->getJson('/api/v1/attendance/unmatched-punches')->assertUnauthorized();
    });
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

describe('POST attendance/unmatched-punches/link', function () {
    it('sets the fingerprint ID, assigns every unmatched punch, recalculates and audits', function () {
        Event::fake([PunchesRecorded::class]);
        $employee = Employee::factory()->create(['fingerprint_id' => null]);
        $a = AttendancePunch::factory()->unmatched('77')->at('2026-11-20 08:00:00')->create();
        $b = AttendancePunch::factory()->unmatched('77')->at('2026-11-20 16:00:00')->create();
        $c = AttendancePunch::factory()->unmatched('77')->at('2026-11-22 00:30:00')->create(); // UTC: 2026-11-21 21:30
        $voided = AttendancePunch::factory()->unmatched('77')->at('2026-11-23 08:00:00')->voided()->create();
        $other = AttendancePunch::factory()->unmatched('88')->at('2026-11-20 08:00:00')->create();
        $hr = actingAsUser(userWithRoleList(Role::Hr));

        $this->postJson('/api/v1/attendance/unmatched-punches/link', ['fingerprint_id' => '77', 'employee_id' => $employee->id])
            ->assertOk()
            ->assertJsonPath('data', [
                'employee_id' => $employee->id,
                'fingerprint_id' => '77',
                'linked_punches' => 3,
                'dates' => ['2026-11-20', '2026-11-22'],
            ]);

        expect($employee->refresh()->fingerprint_id)->toBe('77')
            ->and(AttendancePunch::query()->whereKey([$a->id, $b->id, $c->id])->pluck('employee_id')->unique()->all())->toBe([$employee->id])
            ->and($voided->refresh()->employee_id)->toBeNull()
            ->and($other->refresh()->employee_id)->toBeNull();

        Event::assertDispatched(PunchesRecorded::class, fn (PunchesRecorded $e) => $e->employeeId === $employee->id && $e->dates === ['2026-11-20', '2026-11-22']);

        $employeeAudit = AuditLog::query()->where('subject_id', $employee->id)->where('action', AuditAction::Updated)->sole();
        expect($employeeAudit->actor_user_id)->toBe($hr->id)
            ->and($employeeAudit->new_values)->toMatchArray(['fingerprint_id' => '77']);

        $punchAudits = AuditLog::query()->where('action', AuditAction::Updated)->whereIn('subject_id', [$a->id, $b->id, $c->id, $voided->id])->get();
        expect($punchAudits->pluck('subject_id')->sort()->values()->all())->toBe(collect([$a->id, $b->id, $c->id])->sort()->values()->all())
            ->and($punchAudits->every(fn (AuditLog $log) => $log->new_values === ['employee_id' => $employee->id] && $log->actor_user_id === $hr->id))->toBeTrue();
    });

    it('links when the employee already has the same fingerprint ID', function () {
        $employee = Employee::factory()->create(['fingerprint_id' => '77']);
        AttendancePunch::factory()->unmatched('77')->at('2026-11-20 08:00:00')->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->postJson('/api/v1/attendance/unmatched-punches/link', ['fingerprint_id' => '77', 'employee_id' => $employee->id])
            ->assertOk()
            ->assertJsonPath('data.linked_punches', 1);

        expect(AuditLog::query()->where('subject_id', $employee->id)->where('action', AuditAction::Updated)->exists())->toBeFalse();
    });

    it('compares fingerprint IDs without leading zeros on both sides', function () {
        $employee = Employee::factory()->create(['fingerprint_id' => '7']);
        $punch = AttendancePunch::factory()->unmatched('7')->at('2026-11-20 08:00:00')->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->postJson('/api/v1/attendance/unmatched-punches/link', ['fingerprint_id' => '0007', 'employee_id' => $employee->id])
            ->assertOk()
            ->assertJsonPath('data.fingerprint_id', '7')
            ->assertJsonPath('data.linked_punches', 1);

        expect($punch->refresh()->employee_id)->toBe($employee->id);
    });

    it('stores the normalized fingerprint ID on an employee without one', function () {
        $employee = Employee::factory()->create(['fingerprint_id' => null]);
        AttendancePunch::factory()->unmatched('42')->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->postJson('/api/v1/attendance/unmatched-punches/link', ['fingerprint_id' => ' 0042 ', 'employee_id' => $employee->id])->assertOk();

        expect($employee->refresh()->fingerprint_id)->toBe('42');
    });

    it('treats a stored un-normalized ID as the same ID', function () {
        $holder = Employee::factory()->create();
        DB::table('employees')->where('id', $holder->id)->update(['fingerprint_id' => '0077']); // legacy value
        $employee = Employee::factory()->create(['fingerprint_id' => null]);
        AttendancePunch::factory()->unmatched('77')->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->postJson('/api/v1/attendance/unmatched-punches/link', ['fingerprint_id' => '77', 'employee_id' => $employee->id])
            ->assertUnprocessable()
            ->assertJsonPath('errors.fingerprint_id.0', __('attendance_import.fingerprint_taken'));

        $this->postJson('/api/v1/attendance/unmatched-punches/link', ['fingerprint_id' => '77', 'employee_id' => $holder->id])
            ->assertOk()
            ->assertJsonPath('data.linked_punches', 1);
    });

    it('links IDs typed with Arabic-Indic or Persian digits and invisible spaces', function (string $typed) {
        $employee = Employee::factory()->create(['fingerprint_id' => null]);
        $punch = AttendancePunch::factory()->unmatched('77')->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->postJson('/api/v1/attendance/unmatched-punches/link', ['fingerprint_id' => $typed, 'employee_id' => $employee->id])
            ->assertOk()
            ->assertJsonPath('data.fingerprint_id', '77')
            ->assertJsonPath('data.linked_punches', 1);

        expect($punch->refresh()->employee_id)->toBe($employee->id)
            ->and($employee->refresh()->fingerprint_id)->toBe('77');
    })->with([
        'arabic-indic with zeros' => ['٠٠٧٧'],
        'persian' => ['۷۷'],
        'nbsp + zero-width space' => ["\u{00A0}77\u{200B}"],
        'bom + arabic letter mark' => ["\u{FEFF}\u{061C}0077"],
    ]);

    it('compares stored values with the same rules (SQL safety net for rows saved around the model)', function () {
        $employee = Employee::factory()->create(['fingerprint_id' => null]);
        $holder = Employee::factory()->create(['fingerprint_id' => null]);
        $punch = AttendancePunch::factory()->unmatched('88')->create();
        DB::table('attendance_punches')->where('id', $punch->id)->update(['fingerprint_id' => "\u{FEFF}٠٨٨\u{00A0}"]);
        DB::table('employees')->where('id', $holder->id)->update(['fingerprint_id' => "۰۰۹۹\u{200F}"]);
        AttendancePunch::factory()->unmatched('99')->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->postJson('/api/v1/attendance/unmatched-punches/link', ['fingerprint_id' => '88', 'employee_id' => $employee->id])
            ->assertOk()
            ->assertJsonPath('data.linked_punches', 1);
        expect($punch->refresh()->employee_id)->toBe($employee->id);

        $this->postJson('/api/v1/attendance/unmatched-punches/link', ['fingerprint_id' => '99', 'employee_id' => $employee->id])
            ->assertUnprocessable(); // employee now has 88
        $other = Employee::factory()->create(['fingerprint_id' => null]);
        $this->postJson('/api/v1/attendance/unmatched-punches/link', ['fingerprint_id' => '99', 'employee_id' => $other->id])
            ->assertUnprocessable()
            ->assertJsonPath('errors.fingerprint_id.0', __('attendance_import.fingerprint_taken'));
    });

    it('does not mix non-numeric IDs that only differ by zeros', function () {
        $employee = Employee::factory()->create(['fingerprint_id' => null]);
        AttendancePunch::factory()->unmatched('A7')->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->postJson('/api/v1/attendance/unmatched-punches/link', ['fingerprint_id' => 'A07', 'employee_id' => $employee->id])
            ->assertUnprocessable()
            ->assertJsonPath('errors.fingerprint_id.0', __('attendance_import.no_unmatched_punches'));
    });

    it('refuses when the employee has a different fingerprint ID', function () {
        $employee = Employee::factory()->create(['fingerprint_id' => '12']);
        $punch = AttendancePunch::factory()->unmatched('77')->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->postJson('/api/v1/attendance/unmatched-punches/link', ['fingerprint_id' => '77', 'employee_id' => $employee->id])
            ->assertUnprocessable()
            ->assertJsonPath('errors.employee_id.0', __('attendance_import.employee_has_other_fingerprint'));

        expect($punch->refresh()->employee_id)->toBeNull();
    });

    it('refuses when another employee (even a deleted one) has this fingerprint ID', function (bool $trashed, string $message) {
        $holder = Employee::factory()->create(['fingerprint_id' => '77']);
        if ($trashed) {
            $holder->delete();
        }
        $employee = Employee::factory()->create(['fingerprint_id' => null]);
        AttendancePunch::factory()->unmatched('77')->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->postJson('/api/v1/attendance/unmatched-punches/link', ['fingerprint_id' => '77', 'employee_id' => $employee->id])
            ->assertUnprocessable()
            ->assertJsonPath('errors.fingerprint_id.0', __($message));

        expect($employee->refresh()->fingerprint_id)->toBeNull();
    })->with([
        'active' => [false, 'attendance_import.fingerprint_taken'],
        'deleted' => [true, 'attendance_import.fingerprint_taken_by_deleted'],
    ]);

    it('matches a punch recorded right after the link', function () {
        // A device punch must fall inside the correction window (G-46 quarantine): pin "now" to the punch day.
        $this->travelTo('2026-11-20 17:00:00');
        $employee = Employee::factory()->create(['fingerprint_id' => null]);
        AttendancePunch::factory()->unmatched('77')->at('2026-11-20 08:00:00')->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->postJson('/api/v1/attendance/unmatched-punches/link', ['fingerprint_id' => '77', 'employee_id' => $employee->id])->assertOk();

        $counts = app(PunchRecorder::class)->recordFromMachine(
            [['fingerprint_id' => '0077', 'punched_at' => CarbonImmutable::parse('2026-11-20 16:00:00')]],
            PunchSource::Device,
        );

        expect($counts)->toBe(['inserted' => 1, 'duplicate' => 0, 'unmatched' => 0, 'quarantined' => 0])
            ->and(AttendancePunch::query()->unmatched()->count())->toBe(0)
            ->and(AttendancePunch::query()->where('employee_id', $employee->id)->count())->toBe(2);
    });

    it('refuses when there are no unmatched punches for the fingerprint ID', function () {
        $employee = Employee::factory()->create(['fingerprint_id' => null]);
        AttendancePunch::factory()->unmatched('77')->voided()->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->postJson('/api/v1/attendance/unmatched-punches/link', ['fingerprint_id' => '77', 'employee_id' => $employee->id])
            ->assertUnprocessable()
            ->assertJsonPath('errors.fingerprint_id.0', __('attendance_import.no_unmatched_punches'));

        expect($employee->refresh()->fingerprint_id)->toBeNull();
    });

    it('validates the input', function () {
        $deleted = Employee::factory()->create();
        $deleted->delete();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->postJson('/api/v1/attendance/unmatched-punches/link', [])->assertUnprocessable()->assertJsonValidationErrors(['fingerprint_id', 'employee_id']);
        $this->postJson('/api/v1/attendance/unmatched-punches/link', ['fingerprint_id' => str_repeat('1', 33), 'employee_id' => $deleted->id])
            ->assertUnprocessable()->assertJsonValidationErrors(['fingerprint_id', 'employee_id']);
    });

    it('is forbidden without attendance.manage, before validation', function (Role $role) {
        actingAsUser(userWithRoleList($role));

        $this->postJson('/api/v1/attendance/unmatched-punches/link', [])->assertForbidden();
    })->with(unmatchedPunchNonManagerRoles());

    it('requires authentication', function () {
        $this->postJson('/api/v1/attendance/unmatched-punches/link', [])->assertUnauthorized();
    });
});
