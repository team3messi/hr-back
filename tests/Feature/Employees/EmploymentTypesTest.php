<?php

declare(strict_types=1);

/*
 * V52: the employment (= contract) types are a list HR edits in the settings: add (copying another type's leave
 * entitlements), edit, cancel, delete (a used type is only cancelled).
 */

use Database\Seeders\LeaveSetupSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Enums\EmploymentType;
use Modules\Employees\Models\Employee;
use Modules\Employees\Models\EmploymentTypeRecord;
use Modules\Identity\Enums\Role;
use Modules\Leave\Models\LeaveEntitlementDefault;

require_once dirname(__DIR__).'/Calendar/helpers.php';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->hr = userWithRoleList(Role::Hr);
    $this->plain = userWithRoleList();
});

function etId(string $code): string
{
    return EmploymentTypeRecord::query()->where('code', $code)->sole()->id;
}

it('starts with the four former types, listed for any account', function () {
    Sanctum::actingAs($this->plain);

    expect($this->getJson('/api/v1/employment-types')->assertOk()->json('data.*.code'))->toBe(['permanent', 'fixed_term', 'part_time', 'trainee']);
});

it('lets only settings managers add, edit or delete', function () {
    Sanctum::actingAs($this->plain);

    $this->postJson('/api/v1/employment-types', [])->assertForbidden();
    $this->patchJson('/api/v1/employment-types/'.etId('permanent'), ['name_ar' => 'x'])->assertForbidden();
    $this->deleteJson('/api/v1/employment-types/'.etId('permanent'))->assertForbidden();
});

it('adds a type with the leave entitlements of another one, and it can be assigned at once', function () {
    $this->seed(LeaveSetupSeeder::class);
    Sanctum::actingAs($this->hr);

    $code = $this->postJson('/api/v1/employment-types', ['name_ar' => 'عقد يومي', 'name_en' => 'Daily', 'requires_end_date' => true, 'copy_leave_from' => 'permanent'])
        ->assertCreated()->json('data.code');

    expect(LeaveEntitlementDefault::query()->where('employment_type', $code)->count())
        ->toBe(LeaveEntitlementDefault::query()->where('employment_type', 'permanent')->count())->toBeGreaterThan(0)
        ->and(EmploymentType::of($code)->requiresEndDate())->toBeTrue()
        ->and($this->getJson('/api/v1/labels', ['Accept-Language' => 'ar'])->json("data.employment_type.{$code}"))->toBe('عقد يومي');

    $employee = Employee::factory()->create();
    $this->patchJson("/api/v1/employees/{$employee->id}", ['employment_type' => $code])->assertOk()->assertJsonPath('data.employment_type', $code);
    $this->getJson("/api/v1/employees?employment_type={$code}")->assertOk()->assertJsonPath('meta.total', 1);
});

it('requires a unique Arabic name and a known source of leave entitlements', function () {
    Sanctum::actingAs($this->hr);

    $this->postJson('/api/v1/employment-types', ['name_ar' => 'دائم', 'copy_leave_from' => 'nope'])
        ->assertStatus(422)->assertJsonValidationErrors(['name_ar', 'copy_leave_from']);
});

it('cancels a used type instead of deleting it: not assignable any more, old records keep it', function () {
    $employee = Employee::factory()->create(['employment_type' => EmploymentType::trainee()]);
    Sanctum::actingAs($this->hr);

    $this->deleteJson('/api/v1/employment-types/'.etId('trainee'))->assertOk()->assertJsonPath('data.deleted', false);

    expect(EmploymentTypeRecord::query()->where('code', 'trainee')->sole()->is_active)->toBeFalse()
        ->and($employee->fresh()?->employment_type)->toBe(EmploymentType::trainee());

    $other = Employee::factory()->create();
    $this->patchJson("/api/v1/employees/{$other->id}", ['employment_type' => 'trainee'])->assertStatus(422);
    // Its own cancelled type may be sent back unchanged.
    $this->patchJson("/api/v1/employees/{$employee->id}", ['employment_type' => 'trainee'])->assertOk();
});

it('deletes an unused type, but never the last active one', function () {
    Sanctum::actingAs($this->hr);

    $this->deleteJson('/api/v1/employment-types/'.etId('part_time'))->assertOk()->assertJsonPath('data.deleted', true);
    expect(DB::table('employment_types')->where('code', 'part_time')->exists())->toBeFalse();

    EmploymentTypeRecord::query()->where('code', '!=', 'permanent')->update(['is_active' => false]);
    $this->deleteJson('/api/v1/employment-types/'.etId('permanent'))->assertStatus(422);
    $this->patchJson('/api/v1/employment-types/'.etId('permanent'), ['is_active' => false])->assertStatus(422);
});
