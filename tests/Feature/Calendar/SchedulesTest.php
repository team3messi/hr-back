<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Modules\Calendar\Models\ScheduleAssignment;
use Modules\Calendar\Models\ScheduleOverride;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Identity\Enums\Role;
use Modules\Organization\Models\Department;
use Modules\Shared\Services\Settings;

require_once __DIR__.'/w3_helpers.php';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
});

function w3SchedulePayload(array $overrides = []): array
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
        w3ActingAs(w3User($role));

        $this->getJson('/api/v1/schedules?per_page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonCount(6, 'data.0.days')
            ->assertJsonStructure(['data' => [['id', 'name', 'name_ar', 'name_en', 'is_active', 'days' => [['weekday', 'starts_at', 'ends_at', 'crosses_midnight']]]]]);
    })->with([[Role::Hr], [Role::Administration]]);

    it('filters by is_active', function () {
        WorkSchedule::factory()->create(['is_active' => false]);
        WorkSchedule::factory()->create();
        w3ActingAs(w3User(Role::Hr));

        $this->getJson('/api/v1/schedules?is_active=0')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.is_active', false);
    });

    it('rejects per_page above 100', function () {
        w3ActingAs(w3User(Role::Hr));

        $this->getJson('/api/v1/schedules?per_page=101')->assertUnprocessable()->assertJsonValidationErrors('per_page');
    });

    it('is forbidden for roles without schedules.view_all', function (Role $role) {
        w3ActingAs(w3User($role));

        $this->getJson('/api/v1/schedules')->assertForbidden();
    })->with(w3PlainRoles());

    it('is forbidden for a department manager', function () {
        w3ActingAs(w3ManagerOf(Department::factory()->create()));

        $this->getJson('/api/v1/schedules')->assertForbidden();
    });

    it('requires authentication', function () {
        $this->getJson('/api/v1/schedules')->assertUnauthorized();
    });
});

describe('GET schedules/{id}', function () {
    it('shows a schedule', function () {
        $schedule = WorkSchedule::factory()->withHours('09:00', '17:00', [0])->create();
        w3ActingAs(w3User(Role::Administration));

        $this->getJson("/api/v1/schedules/{$schedule->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $schedule->id)
            ->assertJsonPath('data.days.0', ['weekday' => 0, 'starts_at' => '09:00', 'ends_at' => '17:00', 'crosses_midnight' => false]);
    });

    it('is forbidden without schedules.view_all', function () {
        w3ActingAs(w3User());

        $this->getJson('/api/v1/schedules/'.WorkSchedule::factory()->create()->id)->assertForbidden();
    });

    it('returns 404 for an unknown schedule', function () {
        w3ActingAs(w3User(Role::Hr));

        $this->getJson('/api/v1/schedules/0195f3b0-0000-7000-8000-000000000000')->assertNotFound();
    });
});

describe('POST schedules', function () {
    it('creates a schedule with days', function () {
        w3ActingAs(w3User(Role::Hr));

        $response = $this->postJson('/api/v1/schedules', w3SchedulePayload())
            ->assertCreated()
            ->assertJsonPath('data.name_ar', 'الدوام الصباحي')
            ->assertJsonPath('data.is_active', true)
            ->assertJsonCount(2, 'data.days');

        expect(WorkSchedule::query()->findOrFail($response->json('data.id'))->days)->toHaveCount(2);
    });

    it('accepts a night shift that ends the next day', function () {
        w3ActingAs(w3User(Role::Hr));

        $this->postJson('/api/v1/schedules', w3SchedulePayload([
            'days' => [['weekday' => 4, 'starts_at' => '22:00', 'ends_at' => '06:00', 'crosses_midnight' => true]],
        ]))->assertCreated()->assertJsonPath('data.days.0.crosses_midnight', true);
    });

    it('validates the payload', function (array $payload, string $error) {
        w3ActingAs(w3User(Role::Hr));

        $this->postJson('/api/v1/schedules', w3SchedulePayload($payload))->assertUnprocessable()->assertJsonValidationErrors($error);
    })->with([
        'missing name' => [['name_ar' => null], 'name_ar'],
        'weekday out of range' => [['days' => [['weekday' => 7, 'starts_at' => '08:00', 'ends_at' => '16:00']]], 'days.0.weekday'],
        'bad time format' => [['days' => [['weekday' => 0, 'starts_at' => '8am', 'ends_at' => '16:00']]], 'days.0.starts_at'],
        'duplicate weekday' => [['days' => [['weekday' => 0, 'starts_at' => '08:00', 'ends_at' => '16:00'], ['weekday' => 0, 'starts_at' => '09:00', 'ends_at' => '16:00']]], 'days.1.weekday'],
        'end before start' => [['days' => [['weekday' => 0, 'starts_at' => '16:00', 'ends_at' => '08:00']]], 'days.0.ends_at'],
        'night shift ending after start' => [['days' => [['weekday' => 0, 'starts_at' => '08:00', 'ends_at' => '16:00', 'crosses_midnight' => true]]], 'days.0.ends_at'],
        'hours on the weekend (Friday)' => [['days' => [['weekday' => 5, 'starts_at' => '08:00', 'ends_at' => '16:00']]], 'days.0.weekday'],
    ]);

    it('follows the weekend setting when rejecting weekend hours', function () {
        app(Settings::class)->set('weekend_days', [6]);
        w3ActingAs(w3User(Role::Hr));

        $this->postJson('/api/v1/schedules', w3SchedulePayload())->assertUnprocessable()->assertJsonValidationErrors('days.0.weekday');
        $this->postJson('/api/v1/schedules', w3SchedulePayload([
            'name_ar' => 'جمعة',
            'days' => [['weekday' => 5, 'starts_at' => '08:00', 'ends_at' => '16:00']],
        ]))->assertCreated();
    });

    it('returns the business message in the request language', function () {
        w3ActingAs(w3User(Role::Hr));
        $payload = w3SchedulePayload(['days' => [['weekday' => 5, 'starts_at' => '08:00', 'ends_at' => '16:00']]]);

        expect($this->postJson('/api/v1/schedules', $payload, ['Accept-Language' => 'en'])->json('errors')['days.0.weekday'][0])
            ->toBe('Working hours cannot be placed on a weekend day.')
            ->and($this->postJson('/api/v1/schedules', $payload, ['Accept-Language' => 'ar'])->json('errors')['days.0.weekday'][0])
            ->toBe('لا يمكن تحديد ساعات عمل في يوم عطلة أسبوعية.');
    });

    it('rejects a duplicate Arabic name', function () {
        WorkSchedule::factory()->create(['name_ar' => 'الدوام الصباحي']);
        w3ActingAs(w3User(Role::Hr));

        $this->postJson('/api/v1/schedules', w3SchedulePayload())->assertUnprocessable()->assertJsonValidationErrors('name_ar');
    });

    it('is forbidden without schedules.manage', function (Role $role) {
        w3ActingAs(w3User($role));

        $this->postJson('/api/v1/schedules', w3SchedulePayload())->assertForbidden();
    })->with([...w3PlainRoles(), 'administration' => [Role::Administration]]);

    it('requires authentication', function () {
        $this->postJson('/api/v1/schedules', w3SchedulePayload())->assertUnauthorized();
    });
});

describe('PATCH schedules/{id}', function () {
    it('replaces all days when days are sent', function () {
        $schedule = WorkSchedule::factory()->withHours()->create();
        w3ActingAs(w3User(Role::Hr));

        $this->patchJson("/api/v1/schedules/{$schedule->id}", ['days' => [['weekday' => 1, 'starts_at' => '07:30', 'ends_at' => '15:30']]])
            ->assertOk()
            ->assertJsonCount(1, 'data.days')
            ->assertJsonPath('data.days.0.starts_at', '07:30');
    });

    it('keeps the days when days are omitted', function () {
        $schedule = WorkSchedule::factory()->withHours()->create();
        w3ActingAs(w3User(Role::Hr));

        $this->patchJson("/api/v1/schedules/{$schedule->id}", ['name_en' => 'Renamed', 'is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.name_en', 'Renamed')
            ->assertJsonPath('data.is_active', false)
            ->assertJsonCount(6, 'data.days');
    });

    it('allows keeping its own name', function () {
        $schedule = WorkSchedule::factory()->create();
        w3ActingAs(w3User(Role::Hr));

        $this->patchJson("/api/v1/schedules/{$schedule->id}", ['name_ar' => $schedule->name_ar])->assertOk();
    });

    it('rejects weekend hours', function () {
        $schedule = WorkSchedule::factory()->create();
        w3ActingAs(w3User(Role::Hr));

        $this->patchJson("/api/v1/schedules/{$schedule->id}", ['days' => [['weekday' => 5, 'starts_at' => '08:00', 'ends_at' => '12:00']]])
            ->assertUnprocessable()->assertJsonValidationErrors('days.0.weekday');
    });

    it('is forbidden for administration', function () {
        w3ActingAs(w3User(Role::Administration));

        $this->patchJson('/api/v1/schedules/'.WorkSchedule::factory()->create()->id, ['name_en' => 'x'])->assertForbidden();
    });
});

describe('DELETE schedules/{id}', function () {
    it('deletes an unused schedule', function () {
        $schedule = WorkSchedule::factory()->withHours()->create();
        w3ActingAs(w3User(Role::Hr));

        $this->deleteJson("/api/v1/schedules/{$schedule->id}")->assertNoContent();

        expect(WorkSchedule::query()->find($schedule->id))->toBeNull();
    });

    it('is blocked while an assignment uses the schedule', function () {
        $assignment = ScheduleAssignment::factory()->create();
        w3ActingAs(w3User(Role::Hr));

        $this->deleteJson("/api/v1/schedules/{$assignment->work_schedule_id}")->assertUnprocessable()->assertJsonValidationErrors('schedule');
    });

    it('is blocked while an override uses the schedule', function () {
        $override = ScheduleOverride::factory()->create();
        w3ActingAs(w3User(Role::Hr));

        $this->deleteJson("/api/v1/schedules/{$override->work_schedule_id}")->assertUnprocessable()->assertJsonValidationErrors('schedule');
    });

    it('is forbidden without schedules.manage', function (Role $role) {
        w3ActingAs(w3User($role));

        $this->deleteJson('/api/v1/schedules/'.WorkSchedule::factory()->create()->id)->assertForbidden();
    })->with([...w3PlainRoles(), 'administration' => [Role::Administration]]);

    it('requires authentication', function () {
        $this->deleteJson('/api/v1/schedules/'.WorkSchedule::factory()->create()->id)->assertUnauthorized();
    });
});
