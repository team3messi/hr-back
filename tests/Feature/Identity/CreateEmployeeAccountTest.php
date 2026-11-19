<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Modules\Employees\Models\Employee;
use Modules\Identity\Actions\CreateEmployeeAccount;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;

beforeEach(fn () => $this->seed(RolesAndPermissionsSeeder::class));

it('creates an active account with the employee role, synced name and email, and a temporary password', function () {
    $employee = Employee::factory()->create(['email' => 'ali@company.test']);

    ['user' => $user, 'temporary_password' => $password] = app(CreateEmployeeAccount::class)->handle($employee);

    expect($user->employee_id)->toBe($employee->id)
        ->and($user->email)->toBe('ali@company.test')
        ->and($user->name)->toBe($employee->full_name_ar)
        ->and($user->is_active)->toBeTrue()
        ->and($user->must_change_password)->toBeTrue()
        ->and($user->hasRole('employee'))->toBeTrue()
        ->and(Hash::check($password, $user->password))->toBeTrue()
        ->and($user->password)->not->toBe($password);
});

it('works for employees without an email', function () {
    $employee = Employee::factory()->minimal()->create();

    ['user' => $user] = app(CreateEmployeeAccount::class)->handle($employee);

    expect($user->email)->toBeNull();
});

it('audit-logs the issued temporary password without storing it', function () {
    $employee = Employee::factory()->create();

    ['user' => $user, 'temporary_password' => $password] = app(CreateEmployeeAccount::class)->handle($employee);

    $entry = AuditLog::query()->where('action', AuditAction::TemporaryPasswordIssued)->sole();

    expect($entry->subject_id)->toBe($user->id)
        ->and(json_encode($entry->toArray()))->not->toContain($password);
});

it('refuses to create a second account for the same employee', function () {
    $employee = Employee::factory()->create();
    app(CreateEmployeeAccount::class)->handle($employee);

    app(CreateEmployeeAccount::class)->handle($employee->fresh());
})->throws(ValidationException::class);
