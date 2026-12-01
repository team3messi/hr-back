<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\UploadedFile;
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
    $this->travelTo('2026-11-25 12:00:00');
});

function attlogFile(string ...$lines): UploadedFile
{
    return UploadedFile::fake()->createWithContent('attlog.dat', implode("\r\n", $lines)."\r\n");
}

describe('POST attendance/imports (the fingerprint attlog upload)', function () {
    it('stores every punch, matches linked ids, keeps unknown ids unmatched and lists them', function () {
        Event::fake([PunchesRecorded::class]);
        $employee = Employee::factory()->create(['fingerprint_id' => '18']);
        actingAsUser(userWithRoleList(Role::Hr));

        $this->postJson('/api/v1/attendance/imports', ['file' => attlogFile(
            "      18\t2026-11-24 08:03:27\t1\t0\t1\t0",
            "      18\t2026-11-24 16:10:00\t1\t0\t1\t0",
            "      77\t2026-11-24 08:05:00\t1\t0\t1\t0",
            "      77\t2026-11-25 08:01:00\t1\t0\t1\t0",
        )])->assertCreated()
            ->assertJsonPath('data.inserted', 4)
            ->assertJsonPath('data.duplicates', 0)
            ->assertJsonCount(1, 'data.unmapped')
            ->assertJsonPath('data.unmapped.0.fingerprint_id', '77')
            ->assertJsonPath('data.unmapped.0.punches_count', 2)
            ->assertJsonPath('data.unmapped.0.employee', null);

        expect(AttendancePunch::query()->where('employee_id', $employee->id)->count())->toBe(2)
            ->and(AttendancePunch::query()->whereNull('employee_id')->count())->toBe(2);
    });

    it('never duplicates when the same file is uploaded again', function () {
        actingAsUser(userWithRoleList(Role::Hr));
        $lines = ["      5\t2026-11-24 08:00:00\t1\t0\t1\t0", "      5\t2026-11-24 16:00:00\t1\t0\t1\t0"];

        $this->postJson('/api/v1/attendance/imports', ['file' => attlogFile(...$lines)])
            ->assertCreated()->assertJsonPath('data.inserted', 2)->assertJsonPath('data.duplicates', 0);

        $this->postJson('/api/v1/attendance/imports', ['file' => attlogFile(...$lines)])
            ->assertCreated()->assertJsonPath('data.inserted', 0)->assertJsonPath('data.duplicates', 2);

        expect(AttendancePunch::query()->count())->toBe(2);
    });
});

describe('GET attendance/fingerprints', function () {
    it('lists every id (not paginated) with the linked employee and filters with unmapped', function () {
        $employee = Employee::factory()->create(['fingerprint_id' => '1', 'full_name_ar' => 'علي حسن']);
        AttendancePunch::factory()->at('2026-11-20 08:00:00')->create(['employee_id' => $employee->id, 'fingerprint_id' => '1', 'source' => 'import']);
        AttendancePunch::factory()->at('2026-11-22 16:00:00')->create(['employee_id' => $employee->id, 'fingerprint_id' => '1', 'source' => 'import']);
        AttendancePunch::factory()->at('2026-11-23 08:00:00')->voided()->create(['employee_id' => $employee->id, 'fingerprint_id' => '1', 'source' => 'import']);
        AttendancePunch::factory()->unmatched('88')->at('2026-11-24 08:00:00')->create(['source' => 'import']);
        actingAsUser(userWithRoleList(Role::Hr));

        $this->getJson('/api/v1/attendance/fingerprints')
            ->assertOk()
            ->assertJsonMissingPath('meta')
            ->assertJsonPath('data.0.fingerprint_id', '88')
            ->assertJsonPath('data.0.employee', null)
            ->assertJsonPath('data.1.fingerprint_id', '1')
            ->assertJsonPath('data.1.punches_count', 2)
            ->assertJsonPath('data.1.first_punched_at', '2026-11-20T08:00:00+03:00')
            ->assertJsonPath('data.1.last_punched_at', '2026-11-22T16:00:00+03:00')
            ->assertJsonPath('data.1.employee.id', $employee->id)
            ->assertJsonPath('data.1.employee.name', 'علي حسن');

        $this->getJson('/api/v1/attendance/fingerprints?unmapped=1')->assertJsonCount(1, 'data')->assertJsonPath('data.0.fingerprint_id', '88');
        $this->getJson('/api/v1/attendance/fingerprints?unmapped=0')->assertJsonCount(1, 'data')->assertJsonPath('data.0.fingerprint_id', '1');
    });

    it('is forbidden without attendance.manage and needs authentication', function () {
        $this->getJson('/api/v1/attendance/fingerprints')->assertUnauthorized();

        actingAsUser(userWithRoleList(Role::Employee));
        $this->getJson('/api/v1/attendance/fingerprints')->assertForbidden();
        $this->putJson('/api/v1/attendance/fingerprints/5', ['employee_id' => null])->assertForbidden();
        $this->getJson('/api/v1/attendance/logs')->assertForbidden();
    });
});

describe('PUT attendance/fingerprints/{id}', function () {
    it('links an unmapped id and moves its punches, voided ones too', function () {
        Event::fake([PunchesRecorded::class]);
        $employee = Employee::factory()->create(['fingerprint_id' => null]);
        $a = AttendancePunch::factory()->unmatched('77')->at('2026-11-20 08:00:00')->create(['source' => 'import']);
        $voided = AttendancePunch::factory()->unmatched('77')->at('2026-11-21 08:00:00')->create(['source' => 'import', 'voided_at' => now(), 'void_reason' => 'x']);
        actingAsUser(userWithRoleList(Role::Hr));

        $this->putJson('/api/v1/attendance/fingerprints/77', ['employee_id' => $employee->id])
            ->assertOk()
            ->assertJsonPath('data.fingerprint_id', '77')
            ->assertJsonPath('data.employee_id', $employee->id)
            ->assertJsonPath('data.linked_punches', 2)
            ->assertJsonPath('data.dates', ['2026-11-20']);

        expect($employee->refresh()->fingerprint_id)->toBe('77')
            ->and($a->refresh()->employee_id)->toBe($employee->id)
            ->and($voided->refresh()->employee_id)->toBe($employee->id);

        Event::assertDispatched(PunchesRecorded::class, fn (PunchesRecorded $e) => $e->employeeId === $employee->id && $e->dates === ['2026-11-20']);
    });

    it('re-links: the id leaves the old employee, history moves to the new one, and the new employee\'s old id is replaced', function () {
        Event::fake([PunchesRecorded::class]);
        $old = Employee::factory()->create(['fingerprint_id' => '5']);
        $new = Employee::factory()->create(['fingerprint_id' => '6']);
        $five = AttendancePunch::factory()->at('2026-11-20 08:00:00')->create(['employee_id' => $old->id, 'fingerprint_id' => '5', 'source' => 'import']);
        $fiveVoided = AttendancePunch::factory()->at('2026-11-20 09:00:00')->voided()->create(['employee_id' => $old->id, 'fingerprint_id' => '5', 'source' => 'import']);
        $six = AttendancePunch::factory()->at('2026-11-21 08:00:00')->create(['employee_id' => $new->id, 'fingerprint_id' => '6', 'source' => 'import']);
        $manual = AttendancePunch::factory()->manual()->at('2026-11-20 09:30:00')->create(['employee_id' => $old->id, 'fingerprint_id' => null]);
        actingAsUser(userWithRoleList(Role::Hr));

        $this->putJson('/api/v1/attendance/fingerprints/5', ['employee_id' => $new->id])
            ->assertOk()->assertJsonPath('data.employee_id', $new->id)->assertJsonPath('data.linked_punches', 2);

        expect($old->refresh()->fingerprint_id)->toBeNull()
            ->and($new->refresh()->fingerprint_id)->toBe('5')
            ->and($five->refresh()->employee_id)->toBe($new->id)
            ->and($fiveVoided->refresh()->employee_id)->toBe($new->id)
            ->and($six->refresh()->employee_id)->toBeNull() // the replaced id's punches are unmatched again
            ->and($manual->refresh()->employee_id)->toBe($old->id) // manual punches never move
            ->and(AttendancePunch::query()->count())->toBe(4); // nothing deleted

        Event::assertDispatched(PunchesRecorded::class, fn (PunchesRecorded $e) => $e->employeeId === $old->id && $e->dates === ['2026-11-20']);
        Event::assertDispatched(PunchesRecorded::class, fn (PunchesRecorded $e) => $e->employeeId === $new->id && in_array('2026-11-20', $e->dates, true));
    });

    it('unlinks with a null employee: punches become unmatched, nothing is deleted', function () {
        $employee = Employee::factory()->create(['fingerprint_id' => '5']);
        $punch = AttendancePunch::factory()->at('2026-11-20 08:00:00')->create(['employee_id' => $employee->id, 'fingerprint_id' => '5', 'source' => 'import']);
        actingAsUser(userWithRoleList(Role::Hr));

        $this->putJson('/api/v1/attendance/fingerprints/5', ['employee_id' => null])
            ->assertOk()->assertJsonPath('data.employee_id', null)->assertJsonPath('data.linked_punches', 1);

        expect($employee->refresh()->fingerprint_id)->toBeNull()
            ->and($punch->refresh()->employee_id)->toBeNull()
            ->and(AttendancePunch::query()->count())->toBe(1);
    });

    it('matches ids trimmed and without leading zeros', function () {
        $employee = Employee::factory()->create(['fingerprint_id' => null]);
        $punch = AttendancePunch::factory()->unmatched('18')->at('2026-11-20 08:00:00')->create(['source' => 'import']);
        actingAsUser(userWithRoleList(Role::Hr));

        $this->putJson('/api/v1/attendance/fingerprints/018', ['employee_id' => $employee->id])->assertOk()->assertJsonPath('data.fingerprint_id', '18');

        expect($punch->refresh()->employee_id)->toBe($employee->id);
    });

    it('answers 422 when a deleted employee holds the id, never links one\'s own record, and needs employee_id', function () {
        $deleted = Employee::factory()->create(['fingerprint_id' => '5']);
        $deleted->delete();
        $target = Employee::factory()->create();
        $hr = userWithRoleList(Role::Hr);
        $own = Employee::factory()->create();
        $hr->employee()->associate($own)->save();
        actingAsUser($hr);

        $this->putJson('/api/v1/attendance/fingerprints/5', ['employee_id' => $target->id])->assertUnprocessable();
        $this->putJson('/api/v1/attendance/fingerprints/6', ['employee_id' => $own->id])->assertForbidden();
        $this->putJson('/api/v1/attendance/fingerprints/6', [])->assertUnprocessable();
        expect($deleted->refresh()->fingerprint_id)->toBe('5');
    });
});

describe('employee fingerprint id', function () {
    it('is unique, with an Arabic message, on create and update', function () {
        Employee::factory()->create(['fingerprint_id' => '18']);
        $other = Employee::factory()->create(['fingerprint_id' => null]);
        actingAsUser(userWithRoleList(Role::Hr));

        $this->patchJson("/api/v1/employees/{$other->id}", ['fingerprint_id' => ' 018 '], ['Accept-Language' => 'ar'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.fingerprint_id.0', 'رقم البصمة هذا مسجل لموظف آخر.');

        $this->patchJson("/api/v1/employees/{$other->id}", ['fingerprint_id' => '19'])->assertOk()->assertJsonPath('data.fingerprint_id', '19');
    });
});

describe('GET attendance/logs', function () {
    it('lists raw punches paginated and filtered, read-only', function () {
        $employee = Employee::factory()->create();
        AttendancePunch::factory()->at('2026-11-20 08:00:00')->create(['employee_id' => $employee->id, 'fingerprint_id' => '1', 'source' => 'import']);
        AttendancePunch::factory()->at('2026-11-22 08:00:00')->create(['employee_id' => $employee->id, 'fingerprint_id' => '1', 'source' => 'import']);
        AttendancePunch::factory()->unmatched('9')->at('2026-11-22 09:00:00')->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->getJson('/api/v1/attendance/logs')->assertOk()->assertJsonPath('meta.total', 3);
        $this->getJson("/api/v1/attendance/logs?employee_id={$employee->id}&from=2026-11-21&to=2026-11-22")
            ->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.fingerprint_id', '1')
            ->assertJsonPath('data.0.employee_id', $employee->id);
        $this->getJson('/api/v1/attendance/logs?from=2026-11-22&to=2026-11-21')->assertUnprocessable();
        $this->deleteJson('/api/v1/attendance/logs')->assertStatus(405);
    });
});

describe('PUT attendance/fingerprints/{id}: rules kept from the old unmatched-punches/link', function () {
    it('is forbidden without attendance.manage, before validation', function (Role $role) {
        actingAsUser(userWithRoleList($role));

        $this->putJson('/api/v1/attendance/fingerprints/77', [])->assertForbidden();
    })->with([...plainRoles(), 'deputy_ceo' => [Role::DeputyCeo]]);

    it('links ids typed with Arabic-Indic or Persian digits and invisible spaces', function (string $typed) {
        $employee = Employee::factory()->create(['fingerprint_id' => null]);
        $punch = AttendancePunch::factory()->unmatched('77')->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->putJson('/api/v1/attendance/fingerprints/'.rawurlencode($typed), ['employee_id' => $employee->id])
            ->assertOk()
            ->assertJsonPath('data.fingerprint_id', '77')
            ->assertJsonPath('data.linked_punches', 1);

        expect($punch->refresh()->employee_id)->toBe($employee->id)
            ->and($employee->refresh()->fingerprint_id)->toBe('77');
    })->with([
        'leading zeros' => ['0077'],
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
        DB::table('employees')->where('id', $holder->id)->update(['fingerprint_id' => "۰۰۸۸\u{200F}"]); // legacy value of the same id
        actingAsUser(userWithRoleList(Role::Hr));

        $this->putJson('/api/v1/attendance/fingerprints/88', ['employee_id' => $employee->id])
            ->assertOk()->assertJsonPath('data.linked_punches', 1);

        expect($punch->refresh()->employee_id)->toBe($employee->id)
            ->and($holder->refresh()->fingerprint_id)->toBeNull() // the one id has one holder
            ->and($employee->refresh()->fingerprint_id)->toBe('88');
    });

    it('does not mix non-numeric ids that only differ by zeros', function () {
        $employee = Employee::factory()->create(['fingerprint_id' => null]);
        $punch = AttendancePunch::factory()->unmatched('A7')->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->putJson('/api/v1/attendance/fingerprints/A07', ['employee_id' => $employee->id])
            ->assertOk()->assertJsonPath('data.linked_punches', 0);

        expect($punch->refresh()->employee_id)->toBeNull()
            ->and($employee->refresh()->fingerprint_id)->toBe('A07');
    });

    it('may link an id before any of its punches exist, and later punches match at once', function () {
        $this->travelTo('2026-11-20 17:00:00'); // a device punch must fall inside the correction window (G-46 quarantine)
        $employee = Employee::factory()->create(['fingerprint_id' => null]);
        actingAsUser(userWithRoleList(Role::Hr));

        $this->putJson('/api/v1/attendance/fingerprints/77', ['employee_id' => $employee->id])
            ->assertOk()->assertJsonPath('data.linked_punches', 0)->assertJsonPath('data.dates', []);

        $counts = app(PunchRecorder::class)->recordFromMachine(
            [['fingerprint_id' => '0077', 'punched_at' => CarbonImmutable::parse('2026-11-20 16:00:00')]],
            PunchSource::Device,
        );

        expect($counts)->toBe(['inserted' => 1, 'duplicate' => 0, 'unmatched' => 0, 'quarantined' => 0])
            ->and(AttendancePunch::query()->where('employee_id', $employee->id)->count())->toBe(1);
    });

    it('does nothing when the employee already holds the id, and records who linked what', function () {
        Event::fake([PunchesRecorded::class]);
        $employee = Employee::factory()->create(['fingerprint_id' => '77']);
        $punch = AttendancePunch::factory()->at('2026-11-20 08:00:00')->create(['employee_id' => $employee->id, 'fingerprint_id' => '77', 'source' => 'import']);
        $hr = actingAsUser(userWithRoleList(Role::Hr));

        $this->putJson('/api/v1/attendance/fingerprints/77', ['employee_id' => $employee->id])
            ->assertOk()->assertJsonPath('data.linked_punches', 0);

        expect($punch->refresh()->employee_id)->toBe($employee->id);
        Event::assertNotDispatched(PunchesRecorded::class);

        $audit = AuditLog::query()->where('action', AuditAction::Updated)->where('subject_id', $employee->id)->latest('occurred_at')->firstOrFail();
        expect($audit->actor_user_id)->toBe($hr->id)
            ->and($audit->meta)->toMatchArray(['event' => 'fingerprint_linked', 'fingerprint_id' => '77', 'punches_moved' => 0]);
    });

    it('audits the employee\'s id change and the number of moved punches', function () {
        $employee = Employee::factory()->create(['fingerprint_id' => null]);
        AttendancePunch::factory()->unmatched('77')->at('2026-11-20 08:00:00')->create();
        AttendancePunch::factory()->unmatched('77')->at('2026-11-20 16:00:00')->create();
        $hr = actingAsUser(userWithRoleList(Role::Hr));

        $this->putJson('/api/v1/attendance/fingerprints/77', ['employee_id' => $employee->id])->assertOk();

        $audits = AuditLog::query()->where('action', AuditAction::Updated)->where('subject_id', $employee->id)->get();
        expect($audits->contains(fn (AuditLog $log) => ($log->new_values['fingerprint_id'] ?? null) === '77' && $log->actor_user_id === $hr->id))->toBeTrue()
            ->and($audits->contains(fn (AuditLog $log) => ($log->meta['punches_moved'] ?? null) === 2))->toBeTrue();
    });

    it('validates the employee: a deleted or unknown employee is refused', function () {
        $deleted = Employee::factory()->create();
        $deleted->delete();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->putJson('/api/v1/attendance/fingerprints/77', ['employee_id' => $deleted->id])->assertUnprocessable()->assertJsonValidationErrors(['employee_id']);
        $this->putJson('/api/v1/attendance/fingerprints/77', ['employee_id' => 'not-a-uuid'])->assertUnprocessable()->assertJsonValidationErrors(['employee_id']);
    });

    it('requires authentication', function () {
        $this->putJson('/api/v1/attendance/fingerprints/77', [])->assertUnauthorized();
    });
});
