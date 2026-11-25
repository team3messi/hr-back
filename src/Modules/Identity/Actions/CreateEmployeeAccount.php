<?php

declare(strict_types=1);

namespace Modules\Identity\Actions;

use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Events\TemporaryPasswordIssued;
use Modules\Identity\Models\User;
use Modules\Identity\Services\TemporaryPasswordGenerator;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * Creates the login account of a new employee (agreed Q9): generated temporary password that must be
 * changed at first login, `employee` role, name and email taken from the employee (S2: kept in sync).
 *
 * Returns the plain temporary password: show it to HR ONCE in the API response; it is never stored readable.
 */
final readonly class CreateEmployeeAccount
{
    public function __construct(
        private TemporaryPasswordGenerator $passwords,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  string|null  $email  the login email when it differs from the employee's (HR go-live import's account
     *                              email column); default: the employee's email
     * @return array{user: User, temporary_password: string}
     */
    public function handle(Employee $employee, ?string $email = null): array
    {
        $email = $email === null ? $employee->email : mb_strtolower(trim($email));

        // FR-HI1 (defence in depth): a terminated or deleted employee never gets a login account (SetAccountActive).
        if ($employee->trashed() || $employee->status === EmployeeStatus::Terminated) {
            throw ValidationException::withMessages(['employee' => __('identity.account_employee_terminated')]);
        }

        if ($employee->user()->exists()) {
            throw ValidationException::withMessages([
                'employee' => __('identity.account_already_exists'),
            ]);
        }

        // Owner (H-01): every NEW account has an email address (its reset path); existing ones without stay.
        if ($email === null || $email === '') {
            throw ValidationException::withMessages(['email' => __('identity.new_account_needs_email')]);
        }

        $temporaryPassword = $this->passwords->generate();

        $user = User::query()->create([
            'employee_id' => $employee->id,
            'name' => $employee->full_name_ar,
            'email' => $email,
            'password' => $temporaryPassword,
            'must_change_password' => false, // V36: works at once with the password it was given
            'is_active' => true,
        ]);

        $user->assignRole(Role::Employee->value);

        $actorId = Auth::id();
        $this->audit->record(
            AuditAction::TemporaryPasswordIssued,
            $user,
            meta: ['reason' => 'account_created'],
            actorUserId: is_string($actorId) ? $actorId : null,
        );

        // H-01: the readable password of a brand-new account is shown once to its creator; the holder is told.
        TemporaryPasswordIssued::dispatch($user->id, is_string($actorId) ? $actorId : null);

        return ['user' => $user, 'temporary_password' => $temporaryPassword];
    }
}
