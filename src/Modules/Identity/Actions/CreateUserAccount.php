<?php

declare(strict_types=1);

namespace Modules\Identity\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Enums\Role as RoleName;
use Modules\Identity\Events\ProtectedRolesChanged;
use Modules\Identity\Models\User;
use Modules\Identity\Services\RoleGrantGuard;
use Modules\Identity\Services\TemporaryPasswordGenerator;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * Creates an account WITHOUT an employee record (S7, e.g. an extra system admin).
 * The generated temporary password is returned once and must be changed at first login.
 */
final readonly class CreateUserAccount
{
    public function __construct(
        private TemporaryPasswordGenerator $passwords,
        private AuditLogger $audit,
        private RoleGrantGuard $guard,
    ) {}

    /**
     * Review fix: an account without an employee record holds ONLY system_admin, created by an active CEO or (V39) an
     * active system admin (UserPolicy).
     * system_admin is sensitive, so no password is ever returned: the account gets an unknown random password and a
     * reset link is emailed to its own address (HIGH 1). Audited; the CEO and the Deputy CEO are told (V9).
     *
     * @param  list<string>  $roles
     *
     * @throws ValidationException
     */
    public function handle(string $name, string $email, array $roles, ?User $actor = null): User
    {
        if (array_values(array_unique($roles)) !== [RoleName::SystemAdmin->value]) {
            throw ValidationException::withMessages(['roles' => __('identity.role_requires_employee')]);
        }

        if ($actor !== null) {
            if (! RoleGrantGuard::isActiveCeo($actor) && RoleGrantGuard::isActiveSystemAdmin($actor)) {
                // V39: the system admin may create a system admin account (and nothing else: checked above).
                RoleGrantGuard::checkCombination($roles);
            } else {
                $this->guard->check($actor, null, [], $roles);
            }
        }

        if ($email === '') {
            throw ValidationException::withMessages(['email' => __('identity.reset_link_needs_email')]);
        }

        $user = DB::transaction(function () use ($name, $email, $roles, $actor): User {
            $user = User::query()->create([
                'employee_id' => null,
                'name' => $name,
                'email' => $email,
                'password' => $this->passwords->generate(), // never shown to anyone
                'must_change_password' => false, // V36: no forced change; this unknown password is replaced via the reset link
                'is_active' => true,
            ]);

            RoleGrantGuard::assign(fn () => $user->syncRoles($roles));

            $this->audit->record(AuditAction::RolesChanged, $user, old: ['roles' => []], new: ['roles' => $roles]);

            $status = Password::broker()->sendResetLink(['email' => $email, 'is_active' => true]);

            if ($status !== Password::RESET_LINK_SENT) {
                throw ValidationException::withMessages(['email' => __('identity.reset_link_not_sent')]);
            }

            $this->audit->record(AuditAction::TemporaryPasswordIssued, $user, meta: ['reason' => 'account_created_reset_link_sent']);

            $protected = RoleGrantGuard::protectedChanges([], $roles);

            if ($protected['added'] !== []) {
                ProtectedRolesChanged::dispatch($user->id, $protected['added'], [], $actor?->id);
            }

            return $user;
        });

        return $user->load(['roles', 'employee']);
    }
}
