<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Modules\Calendar\Models\Holiday;
use Modules\Identity\Enums\Role;
use Modules\Organization\Models\Department;

require_once __DIR__.'/w3_helpers.php';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
});

describe('GET holidays', function () {
    it('is readable by every logged-in role', function (Role $role) {
        Holiday::factory()->count(2)->create();
        w3ActingAs(w3User($role));

        $this->getJson('/api/v1/holidays')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonStructure(['data' => [['id', 'name', 'name_ar', 'name_en', 'starts_on', 'ends_on', 'repeats_yearly']], 'meta' => ['total', 'per_page']]);
    })->with([...w3PlainRoles(), 'hr' => [Role::Hr], 'administration' => [Role::Administration]]);

    it('is readable by a department manager', function () {
        w3ActingAs(w3ManagerOf(Department::factory()->create()));

        $this->getJson('/api/v1/holidays')->assertOk();
    });

    it('filters by year, including yearly holidays entered earlier', function () {
        $inYear = Holiday::factory()->create(['starts_on' => '2027-04-01', 'ends_on' => '2027-04-01']);
        $spanning = Holiday::factory()->create(['starts_on' => '2026-12-30', 'ends_on' => '2027-01-02']);
        $repeating = Holiday::factory()->create(['starts_on' => '2025-03-21', 'ends_on' => '2025-03-21', 'repeats_yearly' => true]);
        Holiday::factory()->create(['starts_on' => '2025-05-01', 'ends_on' => '2025-05-01']);
        Holiday::factory()->create(['starts_on' => '2028-03-21', 'ends_on' => '2028-03-21', 'repeats_yearly' => true]);
        w3ActingAs(w3User());

        $ids = collect($this->getJson('/api/v1/holidays?year=2027')->assertOk()->json('data'))->pluck('id')->sort()->values()->all();

        expect($ids)->toBe(collect([$inYear->id, $spanning->id, $repeating->id])->sort()->values()->all());
    });

    it('returns the name in the request language', function () {
        Holiday::factory()->create(['name_ar' => 'عيد', 'name_en' => 'Eid']);
        w3ActingAs(w3User());

        $this->getJson('/api/v1/holidays', ['Accept-Language' => 'en'])->assertJsonPath('data.0.name', 'Eid');
        $this->getJson('/api/v1/holidays', ['Accept-Language' => 'ar'])->assertJsonPath('data.0.name', 'عيد');
    });

    it('validates the year', function () {
        w3ActingAs(w3User());

        $this->getJson('/api/v1/holidays?year=abc')->assertUnprocessable()->assertJsonValidationErrors('year');
    });

    it('requires authentication', function () {
        $this->getJson('/api/v1/holidays')->assertUnauthorized();
    });
});

describe('POST holidays', function () {
    it('creates a single-day holiday when ends_on is omitted', function () {
        w3ActingAs(w3User(Role::Hr));

        $this->postJson('/api/v1/holidays', ['name_ar' => 'عيد', 'starts_on' => '2027-03-21'])
            ->assertCreated()
            ->assertJsonPath('data.starts_on', '2027-03-21')
            ->assertJsonPath('data.ends_on', '2027-03-21')
            ->assertJsonPath('data.repeats_yearly', false);
    });

    it('creates a range and a yearly holiday', function () {
        w3ActingAs(w3User(Role::Hr));

        $this->postJson('/api/v1/holidays', ['name_ar' => 'عيد الفطر', 'starts_on' => '2027-03-10', 'ends_on' => '2027-03-13'])
            ->assertCreated()->assertJsonPath('data.ends_on', '2027-03-13');
        $this->postJson('/api/v1/holidays', ['name_ar' => 'رأس السنة', 'starts_on' => '2026-12-31', 'ends_on' => '2027-01-01', 'repeats_yearly' => true])
            ->assertCreated()->assertJsonPath('data.repeats_yearly', true);
    });

    it('accepts a holiday on a weekend day', function () {
        w3ActingAs(w3User(Role::Hr));

        $this->postJson('/api/v1/holidays', ['name_ar' => 'جمعة', 'starts_on' => '2026-11-20'])->assertCreated();
    });

    it('validates the payload', function (array $payload, string $error) {
        w3ActingAs(w3User(Role::Hr));

        $this->postJson('/api/v1/holidays', ['name_ar' => 'عيد', 'starts_on' => '2027-03-21', ...$payload])
            ->assertUnprocessable()->assertJsonValidationErrors($error);
    })->with([
        'missing name' => [['name_ar' => null], 'name_ar'],
        'missing start' => [['starts_on' => null], 'starts_on'],
        'bad date' => [['starts_on' => '21-03-2027'], 'starts_on'],
        'ends before starts' => [['ends_on' => '2027-03-20'], 'ends_on'],
        'yearly holiday of a whole year' => [['ends_on' => '2028-03-21', 'repeats_yearly' => true], 'ends_on'],
    ]);

    it('is forbidden without schedules.manage', function (Role $role) {
        w3ActingAs(w3User($role));

        $this->postJson('/api/v1/holidays', ['name_ar' => 'عيد', 'starts_on' => '2027-03-21'])->assertForbidden();
    })->with([...w3PlainRoles(), 'administration' => [Role::Administration]]);

    it('is forbidden for a department manager', function () {
        w3ActingAs(w3ManagerOf(Department::factory()->create()));

        $this->postJson('/api/v1/holidays', ['name_ar' => 'عيد', 'starts_on' => '2027-03-21'])->assertForbidden();
    });

    it('requires authentication', function () {
        $this->postJson('/api/v1/holidays', [])->assertUnauthorized();
    });
});

describe('PATCH holidays/{id}', function () {
    it('updates a holiday', function () {
        $holiday = Holiday::factory()->create(['starts_on' => '2027-03-21', 'ends_on' => '2027-03-21']);
        w3ActingAs(w3User(Role::Hr));

        $this->patchJson("/api/v1/holidays/{$holiday->id}", ['ends_on' => '2027-03-23', 'name_en' => 'Nowruz'])
            ->assertOk()
            ->assertJsonPath('data.ends_on', '2027-03-23')
            ->assertJsonPath('data.name_en', 'Nowruz');
    });

    it('validates the resulting dates', function () {
        $holiday = Holiday::factory()->create(['starts_on' => '2027-03-21', 'ends_on' => '2027-03-21']);
        w3ActingAs(w3User(Role::Hr));

        $this->patchJson("/api/v1/holidays/{$holiday->id}", ['starts_on' => '2027-03-22'])
            ->assertUnprocessable()->assertJsonValidationErrors('ends_on');
    });

    it('is forbidden for administration', function () {
        w3ActingAs(w3User(Role::Administration));

        $this->patchJson('/api/v1/holidays/'.Holiday::factory()->create()->id, ['name_en' => 'x'])->assertForbidden();
    });
});

describe('DELETE holidays/{id}', function () {
    it('deletes a holiday', function () {
        $holiday = Holiday::factory()->create();
        w3ActingAs(w3User(Role::Hr));

        $this->deleteJson("/api/v1/holidays/{$holiday->id}")->assertNoContent();

        expect(Holiday::query()->find($holiday->id))->toBeNull();
    });

    it('is forbidden without schedules.manage', function (Role $role) {
        w3ActingAs(w3User($role));

        $this->deleteJson('/api/v1/holidays/'.Holiday::factory()->create()->id)->assertForbidden();
    })->with([...w3PlainRoles(), 'administration' => [Role::Administration]]);

    it('requires authentication', function () {
        $this->deleteJson('/api/v1/holidays/'.Holiday::factory()->create()->id)->assertUnauthorized();
    });
});
