<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Modules\Employees\Models\Employee;
use Modules\Identity\Actions\CreateEmployeeAccount;
use Modules\Notifications\Notifications\InAppNotification;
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
        ->and($user->must_change_password)->toBeFalse() // V36: usable at once
        ->and($user->hasRole('employee'))->toBeTrue()
        ->and(Hash::check($password, $user->password))->toBeTrue()
        ->and($user->password)->not->toBe($password);
});

it('refuses a new account for an employee without an email (owner, H-01)', function () {
    $employee = Employee::factory()->minimal()->create();

    expect(fn () => app(CreateEmployeeAccount::class)->handle($employee))
        ->toThrow(ValidationException::class, __('identity.new_account_needs_email'));
    expect($employee->user()->exists())->toBeFalse();
});

it('tells the holder of a new account that a temporary password was issued (H-01)', function () {
    Notification::fake();
    $employee = Employee::factory()->create();

    ['user' => $user] = app(CreateEmployeeAccount::class)->handle($employee);

    Notification::assertSentTo($user, InAppNotification::class,
        fn ($n): bool => $n->message->kind === 'identity.temporary_password_issued');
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
