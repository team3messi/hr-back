<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Organization\Models\JobTitle;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;

/*
| V52: on a fresh install only the system admin exists, and it cannot create employees. `identity:create-first-hr`
| creates the first HR member (department, job title, employee, account with the hr role) from the server, once:
| it refuses as soon as any account holds hr. Audited; the one-time password is printed once.
*/

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
});

/** @param  array<string, string>  $options */
function createFirstHr(array $options = []): array
{
    $exit = Artisan::call('identity:create-first-hr', [
        '--name' => 'سارة أحمد',
        '--email' => 'Sara.HR@Example.test',
        '--gender' => 'female',
        ...$options,
    ]);

    return [$exit, Artisan::output()];
}

it('creates the department, job title, employee and an hr account with a one-time password', function () {
    [$exit, $output] = createFirstHr();

    expect($exit)->toBe(0);

    $user = User::query()->where('email', 'sara.hr@example.test')->firstOrFail();
    expect($user->is_active)->toBeTrue()
        ->and($user->getRoleNames()->sort()->values()->all())->toBe(['employee', 'hr']);

    $employee = Employee::query()->findOrFail($user->employee_id);
    expect($employee->full_name_ar)->toBe('سارة أحمد')
        ->and($employee->email)->toBe('sara.hr@example.test')
        ->and($employee->department->code)->toBe('HR')
        ->and($employee->jobTitle->name_ar)->toBe('موظف موارد بشرية');

    // The password is printed once and works.
    expect(preg_match('/One-time password: (\S+)/', $output, $m))->toBe(1)
        ->and(Hash::check($m[1], $user->fresh()->password))->toBeTrue();

    expect(AuditLog::query()->where('action', AuditAction::RolesChanged->value)->where('subject_id', $user->id)->exists())->toBeTrue();
});

it('reuses an existing department (by code) and job title (by Arabic name)', function () {
    $department = Department::factory()->create(['code' => 'PEOPLE', 'name_ar' => 'شؤون الموظفين', 'is_active' => true]);
    $title = JobTitle::factory()->create(['name_ar' => 'مسؤول الموارد البشرية', 'is_active' => true]);

    [$exit] = createFirstHr(['--department-code' => 'PEOPLE', '--job-title' => 'مسؤول الموارد البشرية']);

    expect($exit)->toBe(0)
        ->and(Department::query()->where('code', 'PEOPLE')->count())->toBe(1)
        ->and(JobTitle::query()->where('name_ar', 'مسؤول الموارد البشرية')->count())->toBe(1);

    $employee = User::query()->where('email', 'sara.hr@example.test')->firstOrFail()->employee;
    expect($employee->department_id)->toBe($department->id)
        ->and($employee->job_title_id)->toBe($title->id);
});

it('refuses once any account holds hr, and creates nothing', function () {
    tap(User::factory()->forEmployee()->create(['is_active' => false]))->assignRole(['employee', 'hr']);
    $employees = Employee::query()->count();

    [$exit, $output] = createFirstHr();

    expect($exit)->toBe(1)
        ->and($output)->toContain('An HR account already exists')
        ->and(User::query()->where('email', 'sara.hr@example.test')->exists())->toBeFalse()
        ->and(Employee::query()->count())->toBe($employees);
});

it('can run only once', function () {
    expect(createFirstHr()[0])->toBe(0);

    [$exit] = createFirstHr(['--email' => 'second@example.test']);

    expect($exit)->toBe(1)
        ->and(User::query()->where('email', 'second@example.test')->exists())->toBeFalse();
});

it('refuses invalid input and leaves nothing behind', function (array $options, string $field) {
    User::factory()->create(['email' => 'taken@example.test']);
    $counts = [Department::query()->count(), JobTitle::query()->count(), Employee::query()->count()];

    [$exit, $output] = createFirstHr($options);

    expect($exit)->toBe(1)
        ->and($output)->toContain($field)
        ->and([Department::query()->count(), JobTitle::query()->count(), Employee::query()->count()])->toBe($counts);
})->with([
    'no name' => [['--name' => ''], 'name'],
    'bad email' => [['--email' => 'not-an-email'], 'email'],
    'taken email' => [['--email' => 'taken@example.test'], 'email'],
    'bad gender' => [['--gender' => 'other'], 'gender'],
]);

it('refuses an inactive existing department', function () {
    Department::factory()->create(['code' => 'OLD', 'is_active' => false]);

    [$exit] = createFirstHr(['--department-code' => 'OLD']);

    expect($exit)->toBe(1)
        ->and(User::query()->where('email', 'sara.hr@example.test')->exists())->toBeFalse();
});
