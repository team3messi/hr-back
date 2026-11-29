<?php

declare(strict_types=1);

namespace Modules\Identity\Console;

use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Enums\Role;
use Modules\Identity\Events\ProtectedRolesChanged;
use Modules\Identity\Models\User;
use Modules\Identity\Services\RoleGrantGuard;
use Modules\Identity\Services\SensitiveGrant;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * Server-side role grant: the very first CEO, and moving an executive seat (V20: revoke it from the old holder with
 * `identity:revoke-role` first). Needs shell access to the server; audited and announced like any protected change.
 * The seat rules (one CEO, one Deputy CEO, never the same person, never with hr) apply, also under concurrency.
 */
final class GrantRoleCommand extends Command
{
    protected $signature = 'identity:grant-role {email : The account e-mail} {role : The role to add}';

    protected $description = 'Add a role to an account from the server (e.g. the first CEO); audited';

    public function handle(AuditLogger $audit, SensitiveGrant $sensitiveGrant): int
    {
        $role = Role::tryFrom((string) $this->argument('role'));
        $user = User::query()->where('email', (string) $this->argument('email'))->first();

        if ($role === null || $role === Role::Employee) {
            $this->error('Unknown or not grantable role.');

            return self::FAILURE;
        }

        if (! $user instanceof User) {
            $this->error('No account with that e-mail.');

            return self::FAILURE;
        }

        try {
            RoleGrantGuard::assign(function () use ($user, $role, $audit, $sensitiveGrant): void {
                $user = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
                $old = array_values(array_filter($user->getRoleNames()->all(), is_string(...)));

                if (in_array($role->value, $old, true)) {
                    return;
                }

                $new = [...$old, $role->value];
                RoleGrantGuard::checkCombination($new);
                RoleGrantGuard::checkAccountType($user, $new);
                RoleGrantGuard::checkSeats($user, $new);

                $user->assignRole($role->value);
                sort($old);
                sort($new);

                $audit->record(AuditAction::RolesChanged, $user, old: ['roles' => $old], new: ['roles' => $new], meta: ['via' => 'console']);

                $protected = RoleGrantGuard::protectedChanges($old, $new);

                if ($protected['added'] !== []) {
                    ProtectedRolesChanged::dispatch($user->id, $protected['added'], [], null);
                    $sensitiveGrant->secure($user); // V40: signed out everywhere (password kept); G-41: no pending email change
                }
            });
        } catch (ValidationException $e) {
            $this->error($e->validator->errors()->first('roles'));

            return self::FAILURE;
        }

        $this->info("Role {$role->value} granted to {$user->email}.");

        return self::SUCCESS;
    }
}
