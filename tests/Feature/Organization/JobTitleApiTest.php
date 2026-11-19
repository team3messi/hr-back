<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Employees\Models\EmployeeJobHistory;
use Modules\Identity\Enums\Role;
use Modules\Organization\Models\JobTitle;

require_once __DIR__.'/../Employees/Support/helpers.php';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
});

it('lists job titles for every role, paginated, with an is_active filter', function (Role $role) {
    JobTitle::factory()->create(['name_ar' => 'أ', 'is_active' => false]);
    Sanctum::actingAs(w2User([$role], withEmployee: ! in_array($role, [Role::SystemAdmin, Role::Owner], true)));

    $this->getJson('/api/v1/job-titles')->assertOk()->assertJsonStructure(['data' => [['id', 'name', 'name_ar', 'name_en', 'is_active']], 'meta', 'links']);
    expect($this->getJson('/api/v1/job-titles?is_active=0')->json('data.*.name_ar'))->toBe(['أ']);
})->with(Role::cases());

it('requires authentication', function () {
    $jobTitle = JobTitle::factory()->create();

    $this->getJson('/api/v1/job-titles')->assertUnauthorized();
    $this->postJson('/api/v1/job-titles', ['name_ar' => 'س'])->assertUnauthorized();
    $this->patchJson("/api/v1/job-titles/{$jobTitle->id}", ['name_ar' => 'س'])->assertUnauthorized();
    $this->deleteJson("/api/v1/job-titles/{$jobTitle->id}")->assertUnauthorized();
});

it('lets hr and administration create, update and delete job titles', function (Role $role) {
    Sanctum::actingAs(w2User([$role]));

    $id = $this->postJson('/api/v1/job-titles', ['name_ar' => 'محاسب', 'name_en' => 'Accountant'])
        ->assertCreated()
        ->assertJsonPath('data.is_active', true)
        ->json('data.id');

    $this->patchJson("/api/v1/job-titles/{$id}", ['is_active' => false], ['Accept-Language' => 'en'])
        ->assertOk()
        ->assertJsonPath('data.is_active', false)
        ->assertJsonPath('data.name', 'Accountant');

    $this->deleteJson("/api/v1/job-titles/{$id}")->assertNoContent();
    $this->assertDatabaseMissing('job_titles', ['id' => $id]);
})->with([Role::Hr, Role::Administration]);

it('validates required and unique Arabic name', function () {
    $existing = JobTitle::factory()->create(['name_ar' => 'مكرر']);
    $other = JobTitle::factory()->create();
    Sanctum::actingAs(w2User([Role::Hr]));

    $this->postJson('/api/v1/job-titles', [])->assertUnprocessable()->assertJsonValidationErrors('name_ar');
    $this->postJson('/api/v1/job-titles', ['name_ar' => 'مكرر'])->assertUnprocessable()->assertJsonValidationErrors('name_ar');
    $this->patchJson("/api/v1/job-titles/{$other->id}", ['name_ar' => 'مكرر'])->assertUnprocessable()->assertJsonValidationErrors('name_ar');
    $this->patchJson("/api/v1/job-titles/{$existing->id}", ['name_ar' => 'مكرر'])->assertOk();
    $this->patchJson("/api/v1/job-titles/{$existing->id}", ['is_active' => 'maybe'])->assertUnprocessable()->assertJsonValidationErrors('is_active');
});

it('refuses to delete a job title that is in use and says to deactivate it', function () {
    $current = JobTitle::factory()->create();
    Employee::factory()->create(['job_title_id' => $current->id]);

    $formerlyUsed = JobTitle::factory()->create();
    $deletedEmployee = Employee::factory()->create(['job_title_id' => $formerlyUsed->id]);
    $deletedEmployee->delete();

    $inHistory = JobTitle::factory()->create();
    EmployeeJobHistory::factory()->create(['job_title_id' => $inHistory->id]);

    Sanctum::actingAs(w2User([Role::Hr]));

    foreach ([$current, $formerlyUsed, $inHistory] as $jobTitle) {
        $this->deleteJson("/api/v1/job-titles/{$jobTitle->id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['job_title' => __('organization.job_title_in_use')]);
        $this->assertDatabaseHas('job_titles', ['id' => $jobTitle->id]);
    }
});

it('forbids writing for every other role and for a department manager', function (Role $role) {
    $jobTitle = JobTitle::factory()->create();
    Sanctum::actingAs(w2User([$role]));

    $this->postJson('/api/v1/job-titles', ['name_ar' => 'س'])->assertForbidden();
    $this->patchJson("/api/v1/job-titles/{$jobTitle->id}", ['name_ar' => 'س'])->assertForbidden();
    $this->deleteJson("/api/v1/job-titles/{$jobTitle->id}")->assertForbidden();
})->with(w2RolesExcept([Role::Hr, Role::Administration]));
