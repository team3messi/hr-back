<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Modules\Calendar\Models\ScheduleAssignment;
use Modules\Calendar\Models\ScheduleOverride;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Calendar\Models\WorkScheduleDay;
use Modules\Calendar\Models\WorkScheduleVersion;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Organization\Models\Department;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;
use Modules\Shared\Services\Settings;

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
});

function schedulePayload(array $overrides = []): array
{
    return array_merge([
        'name_ar' => 'الدوام الصباحي',
        'name_en' => 'Morning',
        'days' => [
            ['weekday' => 6, 'starts_at' => '08:00', 'ends_at' => '16:00'],
            ['weekday' => 0, 'starts_at' => '08:00', 'ends_at' => '16:00'],
        ],
    ], $overrides);
}

describe('GET schedules', function () {
    it('lists schedules with their days, paginated, for hr and administration', function (Role $role) {
        WorkSchedule::factory()->withHours()->count(3)->create();
        actingAsUser(userWithRoleList($role));

        $this->getJson('/api/v1/schedules?per_page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonCount(6, 'data.0.current_version.days')
            ->assertJsonStructure(['data' => [[
                'id', 'name', 'name_ar', 'name_en', 'is_active',
                'current_version' => ['id', 'effective_from', 'days' => [['weekday', 'starts_at', 'ends_at', 'crosses_midnight']]],
                'versions' => [['id', 'effective_from', 'days']],
            ]]]);
    })->with([[Role::Hr]]);

    it('filters by is_active', function () {
        WorkSchedule::factory()->create(['is_active' => false]);
        WorkSchedule::factory()->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->getJson('/api/v1/schedules?is_active=0')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.is_active', false);
    });

    it('rejects per_page above 100', function () {
        actingAsUser(userWithRoleList(Role::Hr));

        $this->getJson('/api/v1/schedules?per_page=101')->assertUnprocessable()->assertJsonValidationErrors('per_page');
    });

    it('is forbidden for roles without schedules.view_all', function (Role $role) {
        actingAsUser(userWithRoleList($role));

        $this->getJson('/api/v1/schedules')->assertForbidden();
    })->with(plainRoles());

    it('is forbidden for a department manager', function () {
        actingAsUser(managerUserOf(Department::factory()->create()));

        $this->getJson('/api/v1/schedules')->assertForbidden();
    });

    it('requires authentication', function () {
        $this->getJson('/api/v1/schedules')->assertUnauthorized();
    });
});

describe('GET schedules/{id}', function () {
    it('shows a schedule', function () {
        $schedule = WorkSchedule::factory()->withHours('09:00', '17:00', [0])->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->getJson("/api/v1/schedules/{$schedule->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $schedule->id)
            ->assertJsonPath('data.current_version.effective_from', '2000-01-01')
            ->assertJsonPath('data.current_version.days.0', ['weekday' => 0, 'starts_at' => '09:00', 'ends_at' => '17:00', 'crosses_midnight' => false])
            ->assertJsonCount(1, 'data.versions');
    });

    it('shows the version in effect today as current and lists every version oldest first', function () {
        $this->travelTo('2026-11-19 10:00:00');
        $schedule = WorkSchedule::factory()
            ->withHours('08:00', '16:00', [0], effectiveFrom: '2026-01-01')
            ->withHours('09:00', '14:00', [0], effectiveFrom: '2026-11-01')
            ->withHours('10:00', '12:00', [0], effectiveFrom: '2026-12-01')
            ->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->getJson("/api/v1/schedules/{$schedule->id}")
            ->assertOk()
            ->assertJsonPath('data.current_version.effective_from', '2026-11-01')
            ->assertJsonPath('data.current_version.days.0.starts_at', '09:00')
            ->assertJsonPath('data.versions.0.effective_from', '2026-01-01')
            ->assertJsonPath('data.versions.2.effective_from', '2026-12-01')
            ->assertJsonPath('data.versions.2.days.0.starts_at', '10:00');
    });

    it('has no current version when every version starts later', function () {
        $this->travelTo('2026-11-19 10:00:00');
        $schedule = WorkSchedule::factory()->withHours(effectiveFrom: '2026-12-01')->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->getJson("/api/v1/schedules/{$schedule->id}")->assertOk()->assertJsonPath('data.current_version', null)->assertJsonCount(1, 'data.versions');
    });

    it('is forbidden without schedules.view_all', function () {
        actingAsUser(userWithRoleList());

        $this->getJson('/api/v1/schedules/'.WorkSchedule::factory()->create()->id)->assertForbidden();
    });

    it('returns 404 for an unknown schedule', function () {
        actingAsUser(userWithRoleList(Role::Hr));

        $this->getJson('/api/v1/schedules/0195f3b0-0000-7000-8000-000000000000')->assertNotFound();
    });
});

describe('POST schedules', function () {
    it('creates a schedule with its first hours version, effective today by default', function () {
        $this->travelTo('2026-11-19 10:00:00');
        actingAsUser(userWithRoleList(Role::Hr));

        $response = $this->postJson('/api/v1/schedules', schedulePayload())
            ->assertCreated()
            ->assertJsonPath('data.name_ar', 'الدوام الصباحي')
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.current_version.effective_from', '2026-11-19')
            ->assertJsonCount(2, 'data.current_version.days')
            ->assertJsonCount(1, 'data.versions');

        expect(WorkSchedule::query()->findOrFail($response->json('data.id'))->versions->sole()->days)->toHaveCount(2);
    });

    it('creates the first version from a given date, past or future', function (string $date, bool $isCurrent) {
        $this->travelTo('2026-11-19 10:00:00');
        actingAsUser(userWithRoleList(Role::Hr));

        $response = $this->postJson('/api/v1/schedules', schedulePayload(['effective_from' => $date]))
            ->assertCreated()
            ->assertJsonPath('data.versions.0.effective_from', $date);

        expect($response->json('data.current_version') !== null)->toBe($isCurrent);
    })->with([
        'past' => ['2026-01-01', true],
        'future' => ['2026-12-01', false],
    ]);

    it('creates a schedule without hours as an empty first version', function () {
        actingAsUser(userWithRoleList(Role::Hr));

        $this->postJson('/api/v1/schedules', ['name_ar' => 'بلا ساعات'])
            ->assertCreated()
            ->assertJsonCount(1, 'data.versions')
            ->assertJsonCount(0, 'data.versions.0.days');
    });

    it('accepts a night shift that ends the next day', function () {
        actingAsUser(userWithRoleList(Role::Hr));

        $this->postJson('/api/v1/schedules', schedulePayload([
            'days' => [['weekday' => 4, 'starts_at' => '22:00', 'ends_at' => '06:00', 'crosses_midnight' => true]],
        ]))->assertCreated()->assertJsonPath('data.current_version.days.0.crosses_midnight', true);
    });

    it('accepts a night shift that ends exactly when the next day starts', function () {
        actingAsUser(userWithRoleList(Role::Hr));

        $this->postJson('/api/v1/schedules', schedulePayload([
            'days' => [
                ['weekday' => 0, 'starts_at' => '22:00', 'ends_at' => '08:00', 'crosses_midnight' => true],
                ['weekday' => 1, 'starts_at' => '08:00', 'ends_at' => '16:00'],
            ],
        ]))->assertCreated();
    });

    it('validates the payload', function (array $payload, string $error) {
        actingAsUser(userWithRoleList(Role::Hr));

        $this->postJson('/api/v1/schedules', schedulePayload($payload))->assertUnprocessable()->assertJsonValidationErrors($error);
    })->with([
        'missing name' => [['name_ar' => null], 'name_ar'],
        'weekday out of range' => [['days' => [['weekday' => 7, 'starts_at' => '08:00', 'ends_at' => '16:00']]], 'days.0.weekday'],
        'bad time format' => [['days' => [['weekday' => 0, 'starts_at' => '8am', 'ends_at' => '16:00']]], 'days.0.starts_at'],
        'duplicate weekday' => [['days' => [['weekday' => 0, 'starts_at' => '08:00', 'ends_at' => '16:00'], ['weekday' => 0, 'starts_at' => '09:00', 'ends_at' => '16:00']]], 'days.1.weekday'],
        'end before start' => [['days' => [['weekday' => 0, 'starts_at' => '16:00', 'ends_at' => '08:00']]], 'days.0.ends_at'],
        'night shift ending after start' => [['days' => [['weekday' => 0, 'starts_at' => '08:00', 'ends_at' => '16:00', 'crosses_midnight' => true]]], 'days.0.ends_at'],
        'hours on the weekend (Friday)' => [['days' => [['weekday' => 5, 'starts_at' => '08:00', 'ends_at' => '16:00']]], 'days.0.weekday'],
        'night shift overlapping the next day' => [['days' => [
            ['weekday' => 1, 'starts_at' => '08:00', 'ends_at' => '16:00'],
            ['weekday' => 0, 'starts_at' => '22:00', 'ends_at' => '09:00', 'crosses_midnight' => true],
        ]], 'days.1.ends_at'],
        'Saturday night shift overlapping Sunday (week wrap)' => [['days' => [
            ['weekday' => 6, 'starts_at' => '23:00', 'ends_at' => '08:30', 'crosses_midnight' => true],
            ['weekday' => 0, 'starts_at' => '08:00', 'ends_at' => '16:00'],
        ]], 'days.0.ends_at'],
        'bad effective_from' => [['effective_from' => '19/11/2026'], 'effective_from'],
    ]);

    it('follows the weekend setting when rejecting weekend hours', function () {
        app(Settings::class)->set('weekend_days', [6]);
        actingAsUser(userWithRoleList(Role::Hr));

        $this->postJson('/api/v1/schedules', schedulePayload())->assertUnprocessable()->assertJsonValidationErrors('days.0.weekday');
        $this->postJson('/api/v1/schedules', schedulePayload([
            'name_ar' => 'جمعة',
            'days' => [['weekday' => 5, 'starts_at' => '08:00', 'ends_at' => '16:00']],
        ]))->assertCreated();
    });

    it('returns the business message in the request language', function () {
        actingAsUser(userWithRoleList(Role::Hr));
        $payload = schedulePayload(['days' => [['weekday' => 5, 'starts_at' => '08:00', 'ends_at' => '16:00']]]);

        expect($this->postJson('/api/v1/schedules', $payload, ['Accept-Language' => 'en'])->json('errors')['days.0.weekday'][0])
            ->toBe('Working hours cannot be placed on a weekend day.')
            ->and($this->postJson('/api/v1/schedules', $payload, ['Accept-Language' => 'ar'])->json('errors')['days.0.weekday'][0])
            ->toBe('لا يمكن تحديد ساعات عمل في يوم عطلة أسبوعية.');
    });

    it('rejects a duplicate Arabic name', function () {
        WorkSchedule::factory()->create(['name_ar' => 'الدوام الصباحي']);
        actingAsUser(userWithRoleList(Role::Hr));

        $this->postJson('/api/v1/schedules', schedulePayload())->assertUnprocessable()->assertJsonValidationErrors('name_ar');
    });

    it('is forbidden without schedules.manage', function (Role $role) {
        actingAsUser(userWithRoleList($role));

        $this->postJson('/api/v1/schedules', schedulePayload())->assertForbidden();
    })->with([...plainRoles()]);

    it('requires authentication', function () {
        $this->postJson('/api/v1/schedules', schedulePayload())->assertUnauthorized();
    });
});

describe('PATCH schedules/{id}', function () {
    it('creates a new version from effective_from and keeps the old one', function () {
        $this->travelTo('2026-11-19 10:00:00');
        $schedule = WorkSchedule::factory()->withHours()->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->patchJson("/api/v1/schedules/{$schedule->id}", ['effective_from' => '2026-11-19', 'days' => [['weekday' => 1, 'starts_at' => '07:30', 'ends_at' => '15:30']]])
            ->assertOk()
            ->assertJsonPath('data.current_version.effective_from', '2026-11-19')
            ->assertJsonCount(1, 'data.current_version.days')
            ->assertJsonPath('data.current_version.days.0.starts_at', '07:30')
            ->assertJsonCount(2, 'data.versions')
            ->assertJsonCount(6, 'data.versions.0.days');
    });

    it('replaces the version that starts on the same date', function () {
        $this->travelTo('2026-11-19 10:00:00');
        $schedule = WorkSchedule::factory()->withHours()->create();
        actingAsUser(userWithRoleList(Role::Hr));
        $url = "/api/v1/schedules/{$schedule->id}";

        $this->patchJson($url, ['effective_from' => '2026-12-01', 'days' => [['weekday' => 1, 'starts_at' => '07:30', 'ends_at' => '15:30']]])->assertOk();
        $this->patchJson($url, ['effective_from' => '2026-12-01', 'days' => [
            ['weekday' => 2, 'starts_at' => '09:00', 'ends_at' => '13:00'],
            ['weekday' => 3, 'starts_at' => '09:00', 'ends_at' => '13:00'],
        ]])
            ->assertOk()
            ->assertJsonCount(2, 'data.versions')
            ->assertJsonPath('data.versions.1.effective_from', '2026-12-01')
            ->assertJsonCount(2, 'data.versions.1.days')
            ->assertJsonPath('data.versions.1.days.0.weekday', 2);
    });

    it('audit-logs the new version and its days, and each day removed when a version is replaced', function () {
        $this->travelTo('2026-11-19 10:00:00');
        $schedule = WorkSchedule::factory()->withHours()->create();
        $hr = userWithRoleList(Role::Hr);
        actingAsUser($hr);
        $url = "/api/v1/schedules/{$schedule->id}";
        $entries = fn (AuditAction $action, string $model) => AuditLog::query()
            ->where('action', $action)
            ->where('subject_type', (new $model)->getMorphClass())
            ->where('actor_user_id', $hr->id);

        $versionId = $this->patchJson($url, ['effective_from' => '2026-12-01', 'days' => [
            ['weekday' => 1, 'starts_at' => '07:30', 'ends_at' => '15:30'],
            ['weekday' => 2, 'starts_at' => '07:30', 'ends_at' => '15:30'],
        ]])->assertOk()->json('data.versions.1.id');

        $versionEntry = $entries(AuditAction::Created, WorkScheduleVersion::class)->sole();
        expect($versionEntry->subject_id)->toBe($versionId)
            ->and($versionEntry->new_values)->toMatchArray(['work_schedule_id' => $schedule->id])
            ->and($entries(AuditAction::Created, WorkScheduleDay::class)->count())->toBe(2)
            ->and($entries(AuditAction::Created, WorkScheduleDay::class)->get()->every(
                fn (AuditLog $log) => $log->new_values['work_schedule_version_id'] === $versionId,
            ))->toBeTrue();

        // Same date again: the version is reused, its 2 old days are deleted and 1 new day is created.
        $this->patchJson($url, ['effective_from' => '2026-12-01', 'days' => [['weekday' => 3, 'starts_at' => '09:00', 'ends_at' => '13:00']]])->assertOk();

        expect($entries(AuditAction::Deleted, WorkScheduleDay::class)->count())->toBe(2)
            ->and($entries(AuditAction::Created, WorkScheduleDay::class)->count())->toBe(3)
            ->and($entries(AuditAction::Created, WorkScheduleVersion::class)->count())->toBe(1);
    });

    it('requires effective_from with days, and refuses it without days', function () {
        $schedule = WorkSchedule::factory()->withHours()->create();
        actingAsUser(userWithRoleList(Role::Hr));
        $url = "/api/v1/schedules/{$schedule->id}";

        $this->patchJson($url, ['days' => [['weekday' => 1, 'starts_at' => '07:30', 'ends_at' => '15:30']]])
            ->assertUnprocessable()->assertJsonValidationErrors('effective_from');
        $this->patchJson($url, ['effective_from' => '2030-01-01'])
            ->assertUnprocessable()->assertJsonValidationErrors('effective_from');
    });

    it('allows a past effective_from while the schedule is unused', function () {
        $this->travelTo('2026-11-19 10:00:00');
        $schedule = WorkSchedule::factory()->withHours()->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->patchJson("/api/v1/schedules/{$schedule->id}", ['effective_from' => '2026-01-01', 'days' => [['weekday' => 1, 'starts_at' => '07:30', 'ends_at' => '15:30']]])
            ->assertOk()
            ->assertJsonPath('data.current_version.effective_from', '2026-01-01');
    });

    it('refuses a past effective_from once an assignment or override uses the schedule', function (string $usedBy) {
        $this->travelTo('2026-11-19 10:00:00');
        $schedule = WorkSchedule::factory()->withHours()->create();
        $usedBy === 'assignment'
            ? ScheduleAssignment::factory()->create(['work_schedule_id' => $schedule->id])
            : ScheduleOverride::factory()->create(['work_schedule_id' => $schedule->id]);
        actingAsUser(userWithRoleList(Role::Hr));
        $url = "/api/v1/schedules/{$schedule->id}";
        $days = [['weekday' => 1, 'starts_at' => '07:30', 'ends_at' => '15:30']];

        $this->patchJson($url, ['effective_from' => '2026-11-18', 'days' => $days])
            ->assertUnprocessable()->assertJsonValidationErrors('effective_from');
        $this->patchJson($url, ['effective_from' => '2026-11-19', 'days' => $days])->assertOk();
    })->with(['assignment', 'override']);

    it('keeps the old hours for past dates and uses the new hours from effective_from', function () {
        $this->travelTo('2026-11-19 10:00:00');
        $schedule = WorkSchedule::factory()->withHours('08:00', '16:00')->create();
        ScheduleAssignment::factory()->create(['work_schedule_id' => $schedule->id]);
        $employee = Employee::factory()->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->patchJson("/api/v1/schedules/{$schedule->id}", ['effective_from' => '2026-11-22', 'days' => [
            ['weekday' => 0, 'starts_at' => '09:00', 'ends_at' => '14:00'],
        ]])->assertOk();

        $hoursOn = fn (string $date) => $this->getJson("/api/v1/employees/{$employee->id}/schedule?date={$date}")->json('data');

        expect($hoursOn('2026-11-15')['hours']['starts_at'])->toBe('2026-11-15T08:00:00+03:00')
            ->and($hoursOn('2026-11-21')['hours']['starts_at'])->toBe('2026-11-21T08:00:00+03:00')
            ->and($hoursOn('2026-11-22')['hours']['starts_at'])->toBe('2026-11-22T09:00:00+03:00')
            ->and($hoursOn('2026-11-22')['version']['effective_from'])->toBe('2026-11-22')
            ->and($hoursOn('2026-11-23')['hours'])->toBeNull(); // Monday has no hours in the new version

        // Later on, the past dates still show the hours that applied then.
        $this->travelTo('2027-01-10 10:00:00');
        expect($hoursOn('2026-11-15')['hours']['starts_at'])->toBe('2026-11-15T08:00:00+03:00');
    });

    it('keeps the days when days are omitted', function () {
        $schedule = WorkSchedule::factory()->withHours()->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->patchJson("/api/v1/schedules/{$schedule->id}", ['name_en' => 'Renamed', 'is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.name_en', 'Renamed')
            ->assertJsonPath('data.is_active', false)
            ->assertJsonCount(1, 'data.versions')
            ->assertJsonCount(6, 'data.current_version.days');
    });

    it('allows keeping its own name', function () {
        $schedule = WorkSchedule::factory()->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->patchJson("/api/v1/schedules/{$schedule->id}", ['name_ar' => $schedule->name_ar])->assertOk();
    });

    it('rejects weekend hours', function () {
        $schedule = WorkSchedule::factory()->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->patchJson("/api/v1/schedules/{$schedule->id}", ['effective_from' => '2030-01-01', 'days' => [['weekday' => 5, 'starts_at' => '08:00', 'ends_at' => '12:00']]])
            ->assertUnprocessable()->assertJsonValidationErrors('days.0.weekday');
    });

    it('is forbidden for a role without calendar rights (storekeeper)', function () {
        actingAsUser(userWithRoleList(Role::Storekeeper));

        $this->patchJson('/api/v1/schedules/'.WorkSchedule::factory()->create()->id, ['name_en' => 'x'])->assertForbidden();
    });
});

describe('DELETE schedules/{id}', function () {
    it('deletes an unused schedule', function () {
        $schedule = WorkSchedule::factory()->withHours()->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->deleteJson("/api/v1/schedules/{$schedule->id}")->assertNoContent();

        expect(WorkSchedule::query()->find($schedule->id))->toBeNull();
    });

    it('is blocked while an assignment uses the schedule', function () {
        $assignment = ScheduleAssignment::factory()->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->deleteJson("/api/v1/schedules/{$assignment->work_schedule_id}")->assertUnprocessable()->assertJsonValidationErrors('schedule');
    });

    it('is blocked while an override uses the schedule', function () {
        $override = ScheduleOverride::factory()->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->deleteJson("/api/v1/schedules/{$override->work_schedule_id}")->assertUnprocessable()->assertJsonValidationErrors('schedule');
    });

    it('is forbidden without schedules.manage', function (Role $role) {
        actingAsUser(userWithRoleList($role));

        $this->deleteJson('/api/v1/schedules/'.WorkSchedule::factory()->create()->id)->assertForbidden();
    })->with([...plainRoles()]);

    it('requires authentication', function () {
        $this->deleteJson('/api/v1/schedules/'.WorkSchedule::factory()->create()->id)->assertUnauthorized();
    });
});
