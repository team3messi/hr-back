<?php

declare(strict_types=1);

namespace Modules\Identity\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Identity\Events\ProtectedRolesChanged;
use Modules\Identity\Models\User;
use Modules\Identity\Services\RoleGrantGuard;
use Modules\Identity\Services\TemporaryPasswordGenerator;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * Creates an account WITHOUT an employee record (S7, e.g. owner or an extra system admin).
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
     * @param  list<string>  $roles
     * @return array{user: User, temporary_password: string}
     */
    public function handle(string $name, string $email, array $roles, ?User $actor = null): array
    {
        if ($actor !== null) {
            $this->guard->check($actor, null, [], $roles);
        }

        $temporaryPassword = $this->passwords->generate();

        $user = DB::transaction(function () use ($name, $email, $roles, $temporaryPassword, $actor): User {
            $user = User::query()->create([
                'employee_id' => null,
                'name' => $name,
                'email' => $email,
                'password' => $temporaryPassword,
                'must_change_password' => true,
                'is_active' => true,
            ]);

            $user->syncRoles($roles);

            $this->audit->record(AuditAction::RolesChanged, $user, old: ['roles' => []], new: ['roles' => $roles]);
            $this->audit->record(AuditAction::TemporaryPasswordIssued, $user, meta: ['reason' => 'account_created']);

            $protected = RoleGrantGuard::protectedChanges([], $roles);

            if ($protected['added'] !== []) {
                ProtectedRolesChanged::dispatch($user->id, $protected['added'], [], $actor?->id);
            }

            return $user;
        });

        return ['user' => $user->load(['roles', 'employee']), 'temporary_password' => $temporaryPassword];
    }
}
