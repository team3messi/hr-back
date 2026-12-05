<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Enums\EmploymentType;
use Modules\Employees\Models\Employee;
use Modules\Employees\Models\EmployeeJobHistory;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\RefreshToken;
use Modules\Identity\Models\User;
use Modules\Identity\Notifications\ConfirmEmailChange;
use Modules\Identity\Notifications\EmailChangeRequestedNotice;
use Modules\Identity\Services\AuthTokens;
use Modules\Organization\Models\Department;
use Modules\Organization\Models\JobTitle;
use Modules\Shared\Models\AuditLog;

require_once __DIR__.'/Support/helpers.php';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->travelTo('2026-11-19 10:00:00');
});

/** @return array<string, mixed> */
function newEmployeePayload(array $overrides = []): array
{
    return [
        'employee_number' => 'E-9001',
        'full_name_ar' => 'موظف جديد',
        'department_id' => Department::factory()->create()->id,
        'job_title_id' => JobTitle::factory()->create()->id,
        'hire_date' => '2026-11-01',
        'employment_type' => 'permanent',
        'gender' => 'female',
        'email' => 'new.one@example.com', // owner (H-01): every new account needs an email
        ...$overrides,
    ];
}

/** An active employee with an account and a current job-history period starting on the hire date. */
function employeeWithJobHistory(string $hireDate = '2024-01-01', ?EmploymentType $type = null): Employee
{
    $type ??= EmploymentType::permanent();
    $employee = Employee::factory()->create(['hire_date' => $hireDate, 'employment_type' => $type]);
    EmployeeJobHistory::factory()->create([
        'employee_id' => $employee->id,
        'department_id' => $employee->department_id,
        'job_title_id' => $employee->job_title_id,
        'employment_type' => $type,
        'started_on' => $hireDate,
    ]);
    User::factory()->forEmployee($employee)->create();

    return $employee;
}

describe('POST employees', function () {
    it('creates the employee, the first job-history period and the account, returning the temporary password once', function () {
        $hr = userWithRoles([Role::Hr]);
        Sanctum::actingAs($hr);
        $payload = newEmployeePayload(['email' => 'new@example.com']);

        $response = $this->postJson('/api/v1/employees', $payload)
            ->assertCreated()
            ->assertJsonPath('data.employee_number', 'E-9001')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.department.id', $payload['department_id'])
            ->assertJsonStructure(['data', 'account' => ['user_id', 'temporary_password']]);

        $employee = Employee::query()->where('employee_number', 'E-9001')->firstOrFail();
        $user = User::query()->findOrFail($response->json('account.user_id'));

        expect($user->employee_id)->toBe($employee->id)
            ->and($user->email)->toBe('new@example.com')
            ->and($user->must_change_password)->toBeFalse() // V36: usable at once
            ->and($user->hasRole(Role::Employee->value))->toBeTrue()
            ->and(Hash::check($response->json('account.temporary_password'), $user->password))->toBeTrue()
            ->and($employee->jobHistory()->get())->toHaveCount(1)
            ->and($employee->jobHistory()->first())
            ->employment_type->toBe(EmploymentType::permanent())
            ->started_on->toDateString()->toBe('2026-11-01')
            ->ended_on->toBeNull()
            ->department_id->toBe($payload['department_id'])
            ->changed_by_user_id->toBe($hr->id);

        $this->getJson("/api/v1/employees/{$employee->id}")->assertOk()->assertJsonMissingPath('account');
    });

    it('accepts all optional fields', function () {
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->postJson('/api/v1/employees', newEmployeePayload([
            'fingerprint_id' => '777', 'full_name_en' => 'New One', 'date_of_birth' => '1990-05-05',
            'national_id_number' => '199012345678', 'phone' => '07700000000', 'address' => 'Baghdad',
        ]))
            ->assertCreated()
            ->assertJsonPath('data.fingerprint_id', '777')
            ->assertJsonPath('data.date_of_birth', '1990-05-05');
    });

    it('requires the S1 fields', function () {
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->postJson('/api/v1/employees', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['full_name_ar', 'department_id', 'job_title_id', 'hire_date', 'employment_type', 'gender', 'email'])
            ->assertJsonMissingValidationErrors('employee_number');
    });

    it('numbers every new employee emp-0001, emp-0002, … when no number is sent', function () {
        Sanctum::actingAs(userWithRoles([Role::Hr]));
        $without = fn (array $o = []) => collect(newEmployeePayload($o))->except('employee_number')->all();

        $first = $this->postJson('/api/v1/employees', $without())->assertCreated()->assertJsonPath('data.employee_number', 'emp-0001');
        $this->postJson('/api/v1/employees', $without(['email' => 'two@example.com']))->assertCreated()->assertJsonPath('data.employee_number', 'emp-0002');

        // A number of another shape (imported, or typed by hand) is ignored; a gap is never refilled.
        Employee::factory()->create(['employee_number' => 'E-9500']);
        Employee::factory()->create(['employee_number' => 'emp-0010']);
        $this->postJson('/api/v1/employees', $without(['email' => 'three@example.com']))->assertCreated()->assertJsonPath('data.employee_number', 'emp-0011');

        // Deleting the newest employee never hands its number to somebody else.
        Employee::query()->where('employee_number', 'emp-0011')->first()?->delete();
        $this->postJson('/api/v1/employees', $without(['email' => 'four@example.com']))->assertCreated()->assertJsonPath('data.employee_number', 'emp-0012');
        expect($first->json('data.id'))->not->toBeNull();
    });

    it('still accepts a number given by hand (an import file) and refuses a duplicate', function () {
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->postJson('/api/v1/employees', newEmployeePayload(['employee_number' => 'HAND-1']))->assertCreated()->assertJsonPath('data.employee_number', 'HAND-1');
        $this->postJson('/api/v1/employees', newEmployeePayload(['employee_number' => 'HAND-1', 'email' => 'dup@example.com']))
            ->assertUnprocessable()->assertJsonValidationErrors('employee_number');
    });

    it('rejects duplicate employee number, fingerprint ID, national ID and email (also an account email)', function () {
        $existing = Employee::factory()->create();
        User::factory()->create(['email' => 'admin@example.com']);
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->postJson('/api/v1/employees', newEmployeePayload([
            'employee_number' => $existing->employee_number,
            'fingerprint_id' => $existing->fingerprint_id,
            'national_id_number' => $existing->national_id_number,
            'email' => $existing->email,
        ]))->assertUnprocessable()->assertJsonValidationErrors(['employee_number', 'fingerprint_id', 'national_id_number', 'email']);

        $this->postJson('/api/v1/employees', newEmployeePayload(['email' => 'admin@example.com']))
            ->assertUnprocessable()->assertJsonValidationErrors('email');
    });

    it('rejects an inactive department or job title and creates nothing', function () {
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->postJson('/api/v1/employees', newEmployeePayload(['department_id' => Department::factory()->inactive()->create()->id]))
            ->assertUnprocessable()->assertJsonValidationErrors(['department_id' => __('employees.department_inactive')]);
        $this->postJson('/api/v1/employees', newEmployeePayload(['job_title_id' => JobTitle::factory()->create(['is_active' => false])->id]))
            ->assertUnprocessable()->assertJsonValidationErrors(['job_title_id' => __('employees.job_title_inactive')]);

        expect(Employee::query()->where('employee_number', 'E-9001')->exists())->toBeFalse();
    });

    it('rejects bad enum, date and id values', function () {
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->postJson('/api/v1/employees', newEmployeePayload([
            'gender' => 'x', 'employment_type' => 'x', 'hire_date' => '19-11-2026', 'department_id' => 'x',
            'job_title_id' => '0195f0d2-0000-7000-8000-000000000000', 'email' => 'not-an-email', 'date_of_birth' => '2030-01-01',
        ]))->assertUnprocessable()->assertJsonValidationErrors(['gender', 'employment_type', 'hire_date', 'department_id', 'job_title_id', 'email', 'date_of_birth']);
    });

    it('forbids every role without employees.manage, and department managers', function (Role $role) {
        Sanctum::actingAs(userWithRoles([$role], withEmployee: ! in_array($role, [Role::SystemAdmin], true)));

        $this->postJson('/api/v1/employees', newEmployeePayload())->assertForbidden();
    })->with(rolesExcept([Role::Hr]));

    it('requires authentication', function () {
        $this->postJson('/api/v1/employees', [])->assertUnauthorized();
    });
});

describe('the fingerprint ID is optional', function () {
    it('creates employees without one, with an empty string or null (two of them, so nothing collides), and stores null', function () {
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->postJson('/api/v1/employees', newEmployeePayload())
            ->assertCreated()->assertJsonPath('data.fingerprint_id', null);
        $this->postJson('/api/v1/employees', newEmployeePayload(['employee_number' => 'E-9002', 'email' => 'two@example.com', 'fingerprint_id' => '']))
            ->assertCreated()->assertJsonPath('data.fingerprint_id', null);
        $this->postJson('/api/v1/employees', newEmployeePayload(['employee_number' => 'E-9003', 'email' => 'three@example.com', 'fingerprint_id' => null]))
            ->assertCreated()->assertJsonPath('data.fingerprint_id', null);

        expect(Employee::query()->whereNull('fingerprint_id')->count())->toBe(3);
    });

    it('lets an update clear it with an empty string, or leave it out', function () {
        Sanctum::actingAs(userWithRoles([Role::Hr]));
        $employee = Employee::factory()->create(['fingerprint_id' => '31']);

        $this->patchJson("/api/v1/employees/{$employee->id}", ['phone' => '0770 000 0000'])->assertOk();
        expect($employee->refresh()->fingerprint_id)->toBe('31');

        $this->patchJson("/api/v1/employees/{$employee->id}", ['fingerprint_id' => ''])->assertOk()->assertJsonPath('data.fingerprint_id', null);
        expect($employee->refresh()->fingerprint_id)->toBeNull();
    });
});

describe('fingerprint IDs ignore leading zeros (owner decision)', function () {
    it('stores the normalized ID and refuses one that only differs by leading zeros, on create', function () {
        Sanctum::actingAs(userWithRoles([Role::Hr]));
        Employee::factory()->create(['fingerprint_id' => '7']);

        $this->postJson('/api/v1/employees', newEmployeePayload(['fingerprint_id' => '0007']))
            ->assertUnprocessable()->assertJsonValidationErrors('fingerprint_id');
        $this->postJson('/api/v1/employees', newEmployeePayload(['fingerprint_id' => '00420']))
            ->assertCreated()->assertJsonPath('data.fingerprint_id', '420');
        $this->postJson('/api/v1/employees', newEmployeePayload(['employee_number' => 'E-9002', 'fingerprint_id' => 'AB-01', 'email' => 'other@example.com']))
            ->assertCreated()->assertJsonPath('data.fingerprint_id', 'AB-01');
    });

    it('refuses a clash on update and keeps its own ID valid with leading zeros', function () {
        Sanctum::actingAs(userWithRoles([Role::Hr]));
        Employee::factory()->create(['fingerprint_id' => '7']);
        $employee = employeeWithJobHistory();
        $employee->update(['fingerprint_id' => '15']);

        $this->patchJson("/api/v1/employees/{$employee->id}", ['fingerprint_id' => '007'])
            ->assertUnprocessable()->assertJsonValidationErrors('fingerprint_id');
        $this->patchJson("/api/v1/employees/{$employee->id}", ['fingerprint_id' => '0015'])
            ->assertOk()->assertJsonPath('data.fingerprint_id', '15');
        $this->patchJson("/api/v1/employees/{$employee->id}", ['fingerprint_id' => ''])
            ->assertOk()->assertJsonPath('data.fingerprint_id', null);
    });
});

describe('PATCH employees/{id}', function () {
    it('updates the sent fields only', function () {
        $employee = employeeWithJobHistory();
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->patchJson("/api/v1/employees/{$employee->id}", ['phone' => '07811111111', 'full_name_en' => null])
            ->assertOk()
            ->assertJsonPath('data.phone', '07811111111')
            ->assertJsonPath('data.full_name_en', null)
            ->assertJsonPath('data.full_name_ar', $employee->full_name_ar);

        expect($employee->jobHistory()->count())->toBe(1);
    });

    it('copies name changes to the linked account; an email change waits for the new address (G-41)', function () {
        Notification::fake();
        $employee = employeeWithJobHistory();
        $old = $employee->email;
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->patchJson("/api/v1/employees/{$employee->id}", ['email' => 'changed@example.com', 'full_name_ar' => 'اسم جديد'])->assertOk();

        // Nothing changes yet: the employee record and the login keep the old address; the name follows at once.
        expect($employee->fresh()->email)->toBe($old)
            ->and($employee->user()->firstOrFail())->email->toBe($old)->name->toBe('اسم جديد')->pending_email->toBe('changed@example.com');

        $token = null;
        Notification::assertSentOnDemand(
            ConfirmEmailChange::class,
            function ($n, $channels, $notifiable) use (&$token): bool {
                $token = $n->token;

                return $notifiable->routes['mail'] === 'changed@example.com';
            },
        );
        Notification::assertSentOnDemand(
            EmailChangeRequestedNotice::class,
            fn ($n, $channels, $notifiable): bool => $notifiable->routes['mail'] === $old,
        );

        $this->postJson('/api/v1/auth/confirm-email', ['token' => $token])->assertOk();
        expect($employee->fresh()->email)->toBe('changed@example.com')
            ->and($employee->user()->firstOrFail()->email)->toBe('changed@example.com');

        // An account always keeps an email address.
        $this->patchJson("/api/v1/employees/{$employee->id}", ['email' => null])->assertUnprocessable()->assertJsonValidationErrors('email');
    });

    it('keeps its own unique values valid, rejects someone else\'s or another account\'s email', function () {
        $employee = employeeWithJobHistory();
        $other = Employee::factory()->create();
        User::factory()->create(['email' => 'admin@example.com']);
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->patchJson("/api/v1/employees/{$employee->id}", [
            'employee_number' => $employee->employee_number, 'email' => $employee->email, 'fingerprint_id' => $employee->fingerprint_id,
        ])->assertOk();
        $this->patchJson("/api/v1/employees/{$employee->id}", ['employee_number' => $other->employee_number, 'national_id_number' => $other->national_id_number])
            ->assertUnprocessable()->assertJsonValidationErrors(['employee_number', 'national_id_number']);
        $this->patchJson("/api/v1/employees/{$employee->id}", ['email' => 'admin@example.com'])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
    });

    it('closes the current job-history period and opens a new one on a department change (default today)', function () {
        $employee = employeeWithJobHistory();
        $newDepartment = Department::factory()->create();
        $hr = userWithRoles([Role::Hr]);
        Sanctum::actingAs($hr);

        $this->patchJson("/api/v1/employees/{$employee->id}", ['department_id' => $newDepartment->id])
            ->assertOk()
            ->assertJsonPath('data.department.id', $newDepartment->id);

        $periods = $employee->jobHistory()->get();
        expect($periods)->toHaveCount(2)
            ->and($periods[0])->department_id->toBe($newDepartment->id)->started_on->toDateString()->toBe('2026-11-19')->ended_on->toBeNull()
            ->and($periods[0]->changed_by_user_id)->toBe($hr->id)
            ->and($periods[1])->ended_on->toDateString()->toBe('2026-11-18');
    });

    it('uses effective_date for a job-title change', function () {
        $employee = employeeWithJobHistory();
        $newTitle = JobTitle::factory()->create();
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->patchJson("/api/v1/employees/{$employee->id}", ['job_title_id' => $newTitle->id, 'effective_date' => '2025-06-01'])->assertOk();

        $periods = $employee->jobHistory()->get();
        expect($periods[0])->job_title_id->toBe($newTitle->id)->started_on->toDateString()->toBe('2025-06-01')
            ->and($periods[1])->ended_on->toDateString()->toBe('2025-05-31');
    });

    it('corrects the current period in place when effective_date equals its start', function () {
        $employee = employeeWithJobHistory('2024-01-01');
        $newTitle = JobTitle::factory()->create();
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->patchJson("/api/v1/employees/{$employee->id}", ['job_title_id' => $newTitle->id, 'effective_date' => '2024-01-01'])->assertOk();

        expect($employee->jobHistory()->get())->toHaveCount(1)
            ->and($employee->jobHistory()->first())->job_title_id->toBe($newTitle->id)->ended_on->toBeNull();
    });

    it('rejects an effective_date in the future, before the current period, or before the hire date', function () {
        $employee = employeeWithJobHistory('2024-01-01');
        EmployeeJobHistory::query()->where('employee_id', $employee->id)->update(['started_on' => '2025-01-01']);
        $newTitle = JobTitle::factory()->create();
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->patchJson("/api/v1/employees/{$employee->id}", ['job_title_id' => $newTitle->id, 'effective_date' => '2026-11-20'])
            ->assertUnprocessable()->assertJsonValidationErrors('effective_date');
        $this->patchJson("/api/v1/employees/{$employee->id}", ['job_title_id' => $newTitle->id, 'effective_date' => '2024-06-01'])
            ->assertUnprocessable()->assertJsonValidationErrors(['effective_date' => __('employees.effective_date_before_current', ['date' => '2025-01-01'])]);
        $this->patchJson("/api/v1/employees/{$employee->id}", ['job_title_id' => $newTitle->id, 'effective_date' => '2023-12-31'])
            ->assertUnprocessable()->assertJsonValidationErrors(['effective_date' => __('employees.effective_date_before_hire', ['date' => '2024-01-01'])]);

        expect($employee->fresh()?->job_title_id)->not->toBe($newTitle->id)
            ->and($employee->jobHistory()->count())->toBe(1);
    });

    it('rejects moving to an inactive department or job title', function () {
        $employee = employeeWithJobHistory();
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->patchJson("/api/v1/employees/{$employee->id}", ['department_id' => Department::factory()->inactive()->create()->id])
            ->assertUnprocessable()->assertJsonValidationErrors('department_id');
        $this->patchJson("/api/v1/employees/{$employee->id}", ['job_title_id' => JobTitle::factory()->create(['is_active' => false])->id])
            ->assertUnprocessable()->assertJsonValidationErrors('job_title_id');
    });

    it('lets HR correct a terminated employee without re-activating or reopening job history (S13)', function () {
        $employee = Employee::factory()->terminated()->create();
        EmployeeJobHistory::factory()->create(['employee_id' => $employee->id, 'started_on' => '2020-01-01', 'ended_on' => '2026-11-18']);
        $newDepartment = Department::factory()->create();
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->patchJson("/api/v1/employees/{$employee->id}", ['phone' => '07900000000', 'department_id' => $newDepartment->id, 'status' => 'active'])
            ->assertOk()
            ->assertJsonPath('data.status', 'terminated')
            ->assertJsonPath('data.phone', '07900000000');

        expect($employee->jobHistory()->get())->toHaveCount(1)
            ->and($employee->jobHistory()->first()?->ended_on?->toDateString())->toBe('2026-11-18');
    });

    it('forbids every role without employees.manage, including the department manager', function (Role $role) {
        $employee = employeeWithJobHistory();
        Sanctum::actingAs(userWithRoles([$role], withEmployee: ! in_array($role, [Role::SystemAdmin], true)));

        $this->patchJson("/api/v1/employees/{$employee->id}", ['phone' => '1'])->assertStatus(a18Status($role));
    })->with(rolesExcept([Role::Hr]));

    it('forbids a department manager and the employee themself', function () {
        $employee = employeeWithJobHistory();
        $manager = Employee::factory()->inDepartment($employee->department)->create();
        makeDepartmentManager($manager, $employee->department);

        Sanctum::actingAs(userWithRoles(employee: $manager));
        $this->patchJson("/api/v1/employees/{$employee->id}", ['phone' => '1'])->assertForbidden();

        Sanctum::actingAs($employee->user()->firstOrFail());
        $this->patchJson("/api/v1/employees/{$employee->id}", ['phone' => '1'])->assertForbidden();
    });

    it('requires authentication', function () {
        $employee = Employee::factory()->create();

        $this->patchJson("/api/v1/employees/{$employee->id}", ['phone' => '1'])->assertUnauthorized();
    });
});

describe('POST employees/{id}/terminate', function () {
    it('terminates: status, dates, closed history, disabled account and revoked tokens', function () {
        $employee = employeeWithJobHistory();
        $account = $employee->user()->firstOrFail();
        $account->createToken('phone');
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->postJson("/api/v1/employees/{$employee->id}/terminate", ['terminated_at' => '2026-11-15', 'termination_reason' => 'Resigned'])
            ->assertOk()
            ->assertJsonPath('data.status', 'terminated')
            ->assertJsonPath('data.terminated_at', '2026-11-15')
            ->assertJsonPath('data.termination_reason', 'Resigned');

        expect($employee->fresh()?->status)->toBe(EmployeeStatus::Terminated)
            ->and($employee->jobHistory()->first()?->ended_on?->toDateString())->toBe('2026-11-15')
            ->and($account->fresh()?->is_active)->toBeFalse()
            ->and($account->tokens()->count())->toBe(0);
    });

    it('revokes every refresh session of the account: the refresh cookie no longer works', function () {
        $employee = employeeWithJobHistory();
        $account = $employee->user()->firstOrFail();
        $tokens = app(AuthTokens::class);
        $phone = $tokens->issue($account, null, '10.0.0.1', 'phone');
        $laptop = $tokens->issue($account, null, '10.0.0.2', 'laptop');
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->postJson("/api/v1/employees/{$employee->id}/terminate", ['terminated_at' => '2026-11-15', 'termination_reason' => 'Resigned'])
            ->assertOk();

        expect(RefreshToken::query()->where('user_id', $account->id)->count())->toBe(2)
            ->and(RefreshToken::query()->where('user_id', $account->id)->whereNull('revoked_at')->count())->toBe(0)
            ->and($account->tokens()->count())->toBe(0);

        foreach ([$phone, $laptop] as $session) {
            $this->app['auth']->forgetGuards();
            $this->withoutToken()->withCredentials()
                ->withUnencryptedCookie(config()->string('hr.auth.refresh_cookie.name'), $session['refresh_token'])
                ->postJson('/api/v1/auth/refresh')
                ->assertUnauthorized();
        }
    });

    it('works for an employee without an account', function () {
        $employee = Employee::factory()->create(['hire_date' => '2024-01-01']);
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->postJson("/api/v1/employees/{$employee->id}/terminate", ['terminated_at' => '2026-11-19', 'termination_reason' => 'End'])->assertOk();
    });

    it('is blocked while the employee manages a department (P4), listing the departments', function () {
        $employee = employeeWithJobHistory();
        $department = Department::factory()->create(['code' => 'OPS', 'name_ar' => 'العمليات', 'name_en' => null]);
        makeDepartmentManager($employee, $department);
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->postJson("/api/v1/employees/{$employee->id}/terminate", ['terminated_at' => '2026-11-15', 'termination_reason' => 'x'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['employee' => __('employees.manages_departments', ['departments' => 'العمليات (OPS)'])]);

        expect($employee->fresh()?->isActive())->toBeTrue();
    });

    it('rejects a future date, a date before the hire date and an already terminated employee', function () {
        $employee = employeeWithJobHistory('2024-01-01');
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->postJson("/api/v1/employees/{$employee->id}/terminate", ['terminated_at' => '2026-11-20', 'termination_reason' => 'x'])
            ->assertUnprocessable()->assertJsonValidationErrors('terminated_at');
        $this->postJson("/api/v1/employees/{$employee->id}/terminate", ['terminated_at' => '2023-12-31', 'termination_reason' => 'x'])
            ->assertUnprocessable()->assertJsonValidationErrors(['terminated_at' => __('employees.terminated_at_too_early', ['date' => '2024-01-01'])]);
        $this->postJson("/api/v1/employees/{$employee->id}/terminate", [])
            ->assertUnprocessable()->assertJsonValidationErrors(['terminated_at', 'termination_reason']);

        $terminated = Employee::factory()->terminated()->create();
        $this->postJson("/api/v1/employees/{$terminated->id}/terminate", ['terminated_at' => '2026-11-19', 'termination_reason' => 'x'])
            ->assertUnprocessable()->assertJsonValidationErrors(['employee' => __('employees.already_terminated')]);
    });

    it('rejects a date before the start of the current job-history period', function () {
        $employee = employeeWithJobHistory('2024-01-01');
        EmployeeJobHistory::query()->where('employee_id', $employee->id)->update(['started_on' => '2025-03-01']);
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->postJson("/api/v1/employees/{$employee->id}/terminate", ['terminated_at' => '2025-02-01', 'termination_reason' => 'x'])
            ->assertUnprocessable()->assertJsonValidationErrors(['terminated_at' => __('employees.terminated_at_too_early', ['date' => '2025-03-01'])]);
    });

    it('locks the terminated user out of the API', function () {
        $employee = employeeWithJobHistory();
        Sanctum::actingAs(userWithRoles([Role::Hr]));
        $this->postJson("/api/v1/employees/{$employee->id}/terminate", ['terminated_at' => '2026-11-19', 'termination_reason' => 'x'])->assertOk();

        Sanctum::actingAs($employee->user()->firstOrFail()->fresh() ?? throw new RuntimeException);
        $this->getJson('/api/v1/me/profile')->assertForbidden()->assertJsonPath('code', 'account_disabled');
    });

    it('forbids every role without employees.manage', function (Role $role) {
        $employee = employeeWithJobHistory();
        Sanctum::actingAs(userWithRoles([$role], withEmployee: ! in_array($role, [Role::SystemAdmin], true)));

        $this->postJson("/api/v1/employees/{$employee->id}/terminate", ['terminated_at' => '2026-11-19', 'termination_reason' => 'x'])->assertStatus(a18Status($role));
    })->with(rolesExcept([Role::Hr]));

    it('requires authentication', function () {
        $employee = Employee::factory()->create();

        $this->postJson("/api/v1/employees/{$employee->id}/terminate", [])->assertUnauthorized();
    });
});

describe('PATCH employees/{id}: hire-date correction (decision b)', function () {
    it('moves the start of the first job-history period with the hire date', function () {
        $employee = employeeWithJobHistory('2024-01-01');
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->patchJson("/api/v1/employees/{$employee->id}", ['hire_date' => '2024-02-15'])
            ->assertOk()
            ->assertJsonPath('data.hire_date', '2024-02-15');

        expect($employee->jobHistory()->sole()->started_on->toDateString())->toBe('2024-02-15');

        $this->patchJson("/api/v1/employees/{$employee->id}", ['hire_date' => '2023-06-01'])->assertOk();
        expect($employee->jobHistory()->sole()->started_on->toDateString())->toBe('2023-06-01');
    });

    it('moves only the first period when there are several', function () {
        $employee = employeeWithJobHistory('2024-01-01');
        EmployeeJobHistory::query()->where('employee_id', $employee->id)->update(['ended_on' => '2024-12-31']);
        $second = EmployeeJobHistory::factory()->create(['employee_id' => $employee->id, 'started_on' => '2025-01-01']);
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->patchJson("/api/v1/employees/{$employee->id}", ['hire_date' => '2024-03-01'])->assertOk();

        $periods = $employee->jobHistory()->get();
        expect($periods[1]->started_on->toDateString())->toBe('2024-03-01')
            ->and($periods[0]->id)->toBe($second->id)
            ->and($periods[0]->started_on->toDateString())->toBe('2025-01-01');
    });

    it('rejects a hire date after the end of the first period, and in the future', function () {
        $employee = employeeWithJobHistory('2024-01-01');
        EmployeeJobHistory::query()->where('employee_id', $employee->id)->update(['ended_on' => '2024-12-31']);
        EmployeeJobHistory::factory()->create(['employee_id' => $employee->id, 'started_on' => '2025-01-01']);
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->patchJson("/api/v1/employees/{$employee->id}", ['hire_date' => '2025-01-01'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['hire_date' => __('employees.hire_date_after_history', ['date' => '2024-12-31'])]);
        $this->patchJson("/api/v1/employees/{$employee->id}", ['hire_date' => '2026-11-20'])
            ->assertUnprocessable()->assertJsonValidationErrors('hire_date');

        expect($employee->fresh()?->hire_date->toDateString())->toBe('2024-01-01')
            ->and($employee->jobHistory()->get()[1]->started_on->toDateString())->toBe('2024-01-01');
    });

    it('allows a future hire date while the employee has not started yet', function () {
        $employee = employeeWithJobHistory('2026-12-01');
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->patchJson("/api/v1/employees/{$employee->id}", ['hire_date' => '2027-01-15'])
            ->assertOk()
            ->assertJsonPath('data.hire_date', '2027-01-15');
        expect($employee->jobHistory()->sole()->started_on->toDateString())->toBe('2027-01-15');

        $this->patchJson("/api/v1/employees/{$employee->id}", ['hire_date' => '2026-11-10'])->assertOk();
        expect($employee->jobHistory()->sole()->started_on->toDateString())->toBe('2026-11-10');
    });

    it('rejects a future hire date once the employee has started (current hire date today or past)', function (string $current) {
        $employee = employeeWithJobHistory($current);
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->patchJson("/api/v1/employees/{$employee->id}", ['hire_date' => '2026-11-20'])
            ->assertUnprocessable()->assertJsonValidationErrors('hire_date');
        $this->patchJson("/api/v1/employees/{$employee->id}", ['hire_date' => '2026-11-19'])->assertOk();

        expect($employee->jobHistory()->sole()->started_on->toDateString())->toBe('2026-11-19');
    })->with(['started today' => '2026-11-19', 'started earlier' => '2025-05-01']);

    it('corrects the first period in place on a department / job-title change before the employee has started', function () {
        $employee = employeeWithJobHistory('2026-12-01');
        $newDepartment = Department::factory()->create();
        $newTitle = JobTitle::factory()->create();
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->patchJson("/api/v1/employees/{$employee->id}", ['department_id' => $newDepartment->id])
            ->assertOk()
            ->assertJsonPath('data.department.id', $newDepartment->id);
        $this->patchJson("/api/v1/employees/{$employee->id}", ['job_title_id' => $newTitle->id, 'effective_date' => '2026-12-01'])
            ->assertOk();

        expect($employee->jobHistory()->sole())
            ->department_id->toBe($newDepartment->id)
            ->job_title_id->toBe($newTitle->id)
            ->started_on->toDateString()->toBe('2026-12-01')
            ->ended_on->toBeNull();
    });

    it('accepts the corrected hire date as effective_date when both change before start', function () {
        $employee = employeeWithJobHistory('2026-12-01');
        $newTitle = JobTitle::factory()->create();
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->patchJson("/api/v1/employees/{$employee->id}", ['hire_date' => '2027-01-10', 'job_title_id' => $newTitle->id, 'effective_date' => '2027-01-10'])
            ->assertOk();

        expect($employee->jobHistory()->sole())
            ->job_title_id->toBe($newTitle->id)
            ->started_on->toDateString()->toBe('2027-01-10');
    });

    it('rejects an effective_date other than the hire date before the employee has started', function (string $date) {
        $employee = employeeWithJobHistory('2026-12-01');
        $originalTitle = $employee->job_title_id;
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->patchJson("/api/v1/employees/{$employee->id}", ['job_title_id' => JobTitle::factory()->create()->id, 'effective_date' => $date])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['effective_date' => __('employees.effective_date_not_started', ['date' => '2026-12-01'])]);

        expect($employee->jobHistory()->sole()->job_title_id)->toBe($originalTitle)
            ->and($employee->fresh()?->job_title_id)->toBe($originalTitle);
    })->with(['today' => '2026-11-19', 'after hire date' => '2026-12-15']);

    it('keeps the normal move rules once the employee has started today', function () {
        $employee = employeeWithJobHistory('2026-11-19');
        $newDepartment = Department::factory()->create();
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->patchJson("/api/v1/employees/{$employee->id}", ['department_id' => $newDepartment->id, 'effective_date' => '2026-11-20'])
            ->assertUnprocessable()->assertJsonValidationErrors('effective_date');
        $this->patchJson("/api/v1/employees/{$employee->id}", ['department_id' => $newDepartment->id])->assertOk();

        // effective_date (today) equals the current period's start: corrected in place (same-day correction).
        expect($employee->jobHistory()->sole()->department_id)->toBe($newDepartment->id);
    });

    it('still creates employees with a future hire date', function () {
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->postJson('/api/v1/employees', newEmployeePayload(['hire_date' => '2027-02-01']))
            ->assertCreated()
            ->assertJsonPath('data.hire_date', '2027-02-01');
    });

    it('applies the corrected hire date to a job change in the same request', function () {
        $employee = employeeWithJobHistory('2024-01-01');
        $newTitle = JobTitle::factory()->create();
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->patchJson("/api/v1/employees/{$employee->id}", ['hire_date' => '2024-05-01', 'job_title_id' => $newTitle->id, 'effective_date' => '2024-04-01'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['effective_date' => __('employees.effective_date_before_hire', ['date' => '2024-05-01'])]);

        expect($employee->jobHistory()->sole()->started_on->toDateString())->toBe('2024-01-01');
    });

    it('rejects a hire date after the termination date of a terminated employee', function () {
        $employee = Employee::factory()->terminated()->create(['hire_date' => '2024-01-01', 'terminated_at' => '2025-06-30']);
        EmployeeJobHistory::factory()->create(['employee_id' => $employee->id, 'started_on' => '2024-01-01', 'ended_on' => '2025-06-30']);
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->patchJson("/api/v1/employees/{$employee->id}", ['hire_date' => '2025-07-01'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['hire_date' => __('employees.hire_date_after_termination', ['date' => '2025-06-30'])]);

        $this->patchJson("/api/v1/employees/{$employee->id}", ['hire_date' => '2024-03-01'])->assertOk();
        expect($employee->jobHistory()->sole())
            ->started_on->toDateString()->toBe('2024-03-01')
            ->ended_on->toDateString()->toBe('2025-06-30');
    });
});

describe('PATCH employees/{id}: termination correction (decision c)', function () {
    beforeEach(function () {
        $this->terminated = Employee::factory()->terminated()->create([
            'hire_date' => '2024-01-01', 'terminated_at' => '2026-10-31', 'termination_reason' => 'Resigned',
        ]);
        EmployeeJobHistory::factory()->create(['employee_id' => $this->terminated->id, 'started_on' => '2024-01-01', 'ended_on' => '2025-02-28']);
        $this->last = EmployeeJobHistory::factory()->create(['employee_id' => $this->terminated->id, 'started_on' => '2025-03-01', 'ended_on' => '2026-10-31']);
    });

    it('corrects terminated_at and termination_reason; the last period\'s end follows; still terminated; audited', function () {
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->patchJson("/api/v1/employees/{$this->terminated->id}", ['terminated_at' => '2026-09-30', 'termination_reason' => 'Contract ended'])
            ->assertOk()
            ->assertJsonPath('data.status', 'terminated')
            ->assertJsonPath('data.terminated_at', '2026-09-30')
            ->assertJsonPath('data.termination_reason', 'Contract ended');

        expect($this->last->fresh()?->ended_on?->toDateString())->toBe('2026-09-30')
            ->and($this->terminated->jobHistory()->get()[1]->ended_on?->toDateString())->toBe('2025-02-28');

        $log = AuditLog::query()->where('subject_id', $this->terminated->id)->where('action', 'updated')->latest('occurred_at')->firstOrFail();
        expect($log->new_values)->toHaveKey('termination_reason', 'Contract ended')
            ->and($log->new_values['terminated_at'] ?? null)->toStartWith('2026-09-30');
    });

    it('corrects only the reason without touching dates', function () {
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->patchJson("/api/v1/employees/{$this->terminated->id}", ['termination_reason' => 'Retired'])->assertOk();

        expect($this->last->fresh()?->ended_on?->toDateString())->toBe('2026-10-31');
    });

    it('applies the terminate date rules: not in the future, not before the hire date nor the last period', function () {
        Sanctum::actingAs(userWithRoles([Role::Hr]));
        $url = "/api/v1/employees/{$this->terminated->id}";

        $this->patchJson($url, ['terminated_at' => '2026-11-20'])->assertUnprocessable()->assertJsonValidationErrors('terminated_at');
        $this->patchJson($url, ['terminated_at' => '2025-01-15'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['terminated_at' => __('employees.terminated_at_too_early', ['date' => '2025-03-01'])]);
        $this->patchJson($url, ['terminated_at' => '2023-12-31'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['terminated_at' => __('employees.terminated_at_too_early', ['date' => '2024-01-01'])]);
        $this->patchJson($url, ['terminated_at' => null, 'termination_reason' => ''])
            ->assertUnprocessable()->assertJsonValidationErrors(['terminated_at', 'termination_reason']);

        expect($this->terminated->fresh()?->terminated_at?->toDateString())->toBe('2026-10-31');
    });

    it('allows correcting hire date and termination date together', function () {
        $single = Employee::factory()->terminated()->create(['hire_date' => '2024-01-01', 'terminated_at' => '2024-06-30']);
        EmployeeJobHistory::factory()->create(['employee_id' => $single->id, 'started_on' => '2024-01-01', 'ended_on' => '2024-06-30']);
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->patchJson("/api/v1/employees/{$single->id}", ['hire_date' => '2024-08-01', 'terminated_at' => '2025-01-31'])->assertOk();

        expect($single->jobHistory()->sole())
            ->started_on->toDateString()->toBe('2024-08-01')
            ->ended_on->toDateString()->toBe('2025-01-31');
    });

    it('refuses termination fields for an active employee (use terminate instead)', function () {
        $active = employeeWithJobHistory();
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->patchJson("/api/v1/employees/{$active->id}", ['terminated_at' => '2026-11-01'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['terminated_at' => __('employees.not_terminated')]);
        $this->patchJson("/api/v1/employees/{$active->id}", ['termination_reason' => 'x'])
            ->assertUnprocessable()->assertJsonValidationErrors('terminated_at');

        expect($active->fresh())->status->toBe(EmployeeStatus::Active)->terminated_at->toBeNull();
    });

    it('forbids every role without employees.manage', function (Role $role) {
        Sanctum::actingAs(userWithRoles([$role], withEmployee: ! in_array($role, [Role::SystemAdmin], true)));

        $this->patchJson("/api/v1/employees/{$this->terminated->id}", ['termination_reason' => 'x'])->assertStatus(a18Status($role));
    })->with(rolesExcept([Role::Hr]));
});

describe('authorization before validation (review fix 1)', function () {
    it('answers 403 / 404 (A.18: another employee\'s record is hidden from a plain employee), never 422, to an unauthorized user sending a duplicate national ID or email', function () {
        $existing = Employee::factory()->create();
        Sanctum::actingAs(userWithRoles());

        $this->postJson('/api/v1/employees', ['national_id_number' => $existing->national_id_number, 'email' => $existing->email, 'employee_number' => $existing->employee_number])
            ->assertForbidden()
            ->assertJsonMissingPath('errors');
        $this->patchJson("/api/v1/employees/{$existing->id}", ['national_id_number' => Employee::factory()->create()->national_id_number])
            ->assertNotFound()->assertJsonMissingPath('errors');
        $this->postJson("/api/v1/employees/{$existing->id}/terminate", [])->assertNotFound();
        $this->postJson("/api/v1/employees/{$existing->id}/photo", [])->assertNotFound();
        $this->postJson("/api/v1/employees/{$existing->id}/contracts", [])->assertNotFound();
    });
});

describe('termination reason visibility (review fix 8)', function () {
    beforeEach(function () {
        $this->department = Department::factory()->create();
        $this->left = Employee::factory()->inDepartment($this->department)->terminated()->create(['termination_reason' => 'Misconduct']);
    });

    it('hides termination_reason from department managers but shows status and terminated_at', function () {
        $manager = Employee::factory()->inDepartment($this->department)->create();
        makeDepartmentManager($manager, $this->department);
        Sanctum::actingAs(userWithRoles(employee: $manager));

        $this->getJson("/api/v1/employees/{$this->left->id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'terminated')
            ->assertJsonPath('data.terminated_at', $this->left->terminated_at?->toDateString())
            ->assertJsonMissingPath('data.termination_reason');

        $rows = collect($this->getJson('/api/v1/employees')->assertOk()->json('data'))->keyBy('id');
        expect($rows[$this->left->id])->not->toHaveKey('termination_reason')
            ->and($rows[$manager->id])->toHaveKey('termination_reason'); // their own record
    });

    it('shows termination_reason to employees.view_all roles and to the employee themself', function () {
        Sanctum::actingAs(userWithRoles([Role::Ceo]));
        $this->getJson("/api/v1/employees/{$this->left->id}")->assertJsonPath('data.termination_reason', 'Misconduct');

        // An account that is still usable (e.g. before the account was disabled) sees its own reason.
        Sanctum::actingAs(userWithRoles(employee: $this->left));
        $this->getJson('/api/v1/me/profile')->assertJsonPath('data.termination_reason', 'Misconduct');
    });
});

describe('PATCH employees/{id}: employment type history (I4)', function () {
    it('records a trainee converted to permanent as a new period from effective_date', function () {
        $employee = employeeWithJobHistory('2024-01-01', EmploymentType::trainee());
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->patchJson("/api/v1/employees/{$employee->id}", ['employment_type' => 'permanent', 'effective_date' => '2026-07-01'])
            ->assertOk()
            ->assertJsonPath('data.employment_type', 'permanent');

        $periods = $employee->jobHistory()->get();
        expect($periods)->toHaveCount(2)
            ->and($periods[0])->employment_type->toBe(EmploymentType::permanent())->started_on->toDateString()->toBe('2026-07-01')->ended_on->toBeNull()
            ->and($periods[0])->department_id->toBe($employee->department_id)->job_title_id->toBe($employee->job_title_id)
            ->and($periods[1])->employment_type->toBe(EmploymentType::trainee())->ended_on->toDateString()->toBe('2026-06-30');
    });

    it('opens ONE new period when the type, department and job title change together', function () {
        $employee = employeeWithJobHistory('2024-01-01', EmploymentType::trainee());
        $department = Department::factory()->create();
        $title = JobTitle::factory()->create();
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->patchJson("/api/v1/employees/{$employee->id}", [
            'employment_type' => 'fixed_term', 'department_id' => $department->id, 'job_title_id' => $title->id,
        ])->assertOk();

        $periods = $employee->jobHistory()->get();
        expect($periods)->toHaveCount(2)
            ->and($periods[0])->employment_type->toBe(EmploymentType::fixedTerm())->department_id->toBe($department->id)
            ->job_title_id->toBe($title->id)->started_on->toDateString()->toBe('2026-11-19');
    });

    it('applies the today-or-past rule to the effective date (S14)', function () {
        $employee = employeeWithJobHistory('2024-01-01', EmploymentType::trainee());
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->patchJson("/api/v1/employees/{$employee->id}", ['employment_type' => 'permanent', 'effective_date' => '2026-11-20'])
            ->assertUnprocessable()->assertJsonValidationErrors('effective_date');
        $this->patchJson("/api/v1/employees/{$employee->id}", ['employment_type' => 'permanent', 'effective_date' => '2023-12-31'])
            ->assertUnprocessable()->assertJsonValidationErrors('effective_date');

        expect($employee->fresh()?->employment_type)->toBe(EmploymentType::trainee())
            ->and($employee->jobHistory()->sole()->employment_type)->toBe(EmploymentType::trainee());
    });

    it('corrects the first period in place before the employee has started (S23)', function () {
        $employee = employeeWithJobHistory('2026-12-01', EmploymentType::trainee());
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->patchJson("/api/v1/employees/{$employee->id}", ['employment_type' => 'permanent'])->assertOk();

        expect($employee->jobHistory()->sole())
            ->employment_type->toBe(EmploymentType::permanent())
            ->started_on->toDateString()->toBe('2026-12-01');
    });

    it('does not open a period when the type is unchanged, nor for a terminated employee', function () {
        $employee = employeeWithJobHistory('2024-01-01');
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->patchJson("/api/v1/employees/{$employee->id}", ['employment_type' => 'permanent'])->assertOk();
        expect($employee->jobHistory()->count())->toBe(1);

        $terminated = Employee::factory()->terminated()->create();
        EmployeeJobHistory::factory()->create([
            'employee_id' => $terminated->id, 'started_on' => '2024-01-01', 'ended_on' => '2026-01-01',
            'employment_type' => $terminated->employment_type,
        ]);
        $other = $terminated->employment_type === EmploymentType::trainee() ? 'permanent' : 'trainee';

        $this->patchJson("/api/v1/employees/{$terminated->id}", ['employment_type' => $other])->assertOk();
        expect($terminated->jobHistory()->count())->toBe(1);
    });
});
