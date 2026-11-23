<?php

declare(strict_types=1);

/*
| Worker 4 (frontend triage): B2-2 employees/options, W-2 employees/{id}/overview, W-3 me/photo, W-4 me/profile.
| The auditor's contracts are in tests/Security/Frontend/; these cover the module's own behaviour around them.
*/

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Shared\Models\AuditLog;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    $this->travelTo('2026-11-23 10:00:00');
    Storage::fake('local');
    $this->w = CoreWorld::build();
});

it('B2-2: options are active employees only, searchable by name or number, ordered by name', function () {
    $this->w->colleague->employee->forceFill(['full_name_ar' => 'زيد', 'full_name_en' => 'Zaid Picker', 'employee_number' => 'PICK-77'])->save();
    Employee::factory()->inDepartment($this->w->it)->create(['full_name_en' => 'Zaid Gone', 'status' => EmployeeStatus::Terminated, 'terminated_at' => '2026-10-01']);
    Sanctum::actingAs($this->w->hr);

    $this->getJson('/api/v1/employees/options?search=zaid', ['Accept-Language' => 'en'])->assertOk()
        ->assertJsonPath('data', [['id' => $this->w->colleague->employee_id, 'employee_number' => 'PICK-77', 'name' => 'Zaid Picker']]);
    expect(collect($this->getJson('/api/v1/employees/options?search=PICK-7')->json('data'))->pluck('id')->all())->toBe([$this->w->colleague->employee_id])
        ->and($this->getJson('/api/v1/employees/options?search=%25')->assertOk()->json('data'))->toBe([]); // LIKE wildcards are literal
});

it('B2-2: team=1 narrows a head to its subtree; for a non-head viewer it offers nobody', function () {
    Sanctum::actingAs($this->w->gmManager);
    $team = collect($this->getJson('/api/v1/employees/options?team=1&per_page=100')->assertOk()->json('data'))->pluck('id');
    expect($team)->toContain($this->w->employee->employee_id)->not->toContain($this->w->opsWorker->employee_id);

    Sanctum::actingAs($this->w->ceo);
    $this->getJson('/api/v1/employees/options?team=1')->assertOk()->assertJsonCount(0, 'data');
});

it('B2-2: a plain employee and a terminated head are refused', function () {
    Sanctum::actingAs($this->w->employee);
    $this->getJson('/api/v1/employees/options')->assertForbidden();

    $this->w->itManager->forceFill(['is_active' => false])->save();
    Sanctum::actingAs($this->w->itManager->fresh());
    $this->getJson('/api/v1/employees/options')->assertStatus(403);
});

it('W-4: me/profile updates phone / address, ignores any other key, and can clear a value', function () {
    $me = $this->w->employee;
    Sanctum::actingAs($me);
    $this->patchJson('/api/v1/me/profile', ['phone' => '07701239999', 'address' => 'Old street', 'full_name_ar' => 'X'])->assertOk()
        ->assertJsonPath('data.id', $me->employee_id);
    $this->patchJson('/api/v1/me/profile', ['address' => null])->assertOk();

    $employee = $me->employee->fresh();
    expect($employee->phone)->toBe('07701239999')->and($employee->address)->toBeNull()->and($employee->full_name_ar)->not->toBe('X');
    $this->patchJson('/api/v1/me/profile', ['phone' => str_repeat('1', 33)])->assertUnprocessable()->assertJsonValidationErrors('phone');
    expect(AuditLog::query()->where('subject_id', $me->employee_id)->where('actor_user_id', $me->id)->count())->toBeGreaterThanOrEqual(2);
});

it('W-3: me/photo stores the caller\'s photo and replaces the previous one; no employee record → 404', function () {
    $me = $this->w->employee;
    Sanctum::actingAs($me);
    $this->post('/api/v1/me/photo', ['photo' => UploadedFile::fake()->image('a.png', 32, 32)], ['Accept' => 'application/json'])->assertOk();
    $first = $me->employee->fresh()->photo_path;
    $this->post('/api/v1/me/photo', ['photo' => UploadedFile::fake()->image('b.jpg', 32, 32)], ['Accept' => 'application/json'])->assertOk();
    $second = $me->employee->fresh()->photo_path;

    expect($second)->not->toBe($first)->and(Storage::disk('local')->exists((string) $first))->toBeFalse()
        ->and(Storage::disk('local')->exists((string) $second))->toBeTrue();

    Sanctum::actingAs($this->w->sysadmin);
    $this->post('/api/v1/me/photo', ['photo' => UploadedFile::fake()->image('c.png', 32, 32)], ['Accept' => 'application/json'])->assertNotFound();
    $this->patchJson('/api/v1/me/profile', ['phone' => '0770'])->assertNotFound();
});

it('W-2: the overview answers 404 for an unknown employee, and a part is absent when its endpoint refuses', function () {
    Sanctum::actingAs($this->w->hr);
    $this->getJson('/api/v1/employees/'.fake()->uuid().'/overview')->assertNotFound();

    Sanctum::actingAs($this->w->employee);
    $data = $this->getJson("/api/v1/employees/{$this->w->employee->employee_id}/overview")->assertOk()->json('data');
    expect($data)->toHaveKey('profile')->not->toHaveKey('complaints')
        ->and($data['profile']['id'])->toBe($this->w->employee->employee_id);

    Sanctum::actingAs($this->w->itManager);
    $manager = $this->getJson("/api/v1/employees/{$this->w->employee->employee_id}/overview")->assertOk()->json('data');
    $contracts = $this->getJson("/api/v1/employees/{$this->w->employee->employee_id}/contracts")->status();
    expect(array_key_exists('contracts', $manager))->toBe($contracts === 200);
});

it('W-2: after the overview, the outer request is the overview again (no leak of the inner requests)', function () {
    Sanctum::actingAs($this->w->hr);
    $this->getJson("/api/v1/employees/{$this->w->employee->employee_id}/overview")->assertOk();

    expect(request()->path())->toBe("api/v1/employees/{$this->w->employee->employee_id}/overview");
});
