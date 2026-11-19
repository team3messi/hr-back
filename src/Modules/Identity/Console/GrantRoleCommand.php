<?php

declare(strict_types=1);

namespace Modules\Identity\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Enums\Role;
use Modules\Identity\Events\ProtectedRolesChanged;
use Modules\Identity\Models\User;
use Modules\Identity\Services\RoleGrantGuard;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * Server-side role grant, for the very first owner (in the app only an owner may grant ceo / owner).
 * Needs shell access to the server; audited and announced like any protected role change.
 */
final class GrantRoleCommand extends Command
{
    protected $signature = 'identity:grant-role {email : The account e-mail} {role : The role to add}';

    protected $description = 'Add a role to an account from the server (e.g. the first owner); audited';

    public function handle(AuditLogger $audit): int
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

        DB::transaction(function () use ($user, $role, $audit): void {
            $old = array_values(array_filter($user->getRoleNames()->all(), is_string(...)));

            if (in_array($role->value, $old, true)) {
                return;
            }

            $user->assignRole($role->value);
            $new = [...$old, $role->value];
            sort($old);
            sort($new);

            $audit->record(AuditAction::RolesChanged, $user, old: ['roles' => $old], new: ['roles' => $new], meta: ['via' => 'console']);

            $protected = RoleGrantGuard::protectedChanges($old, $new);

            if ($protected['added'] !== []) {
                ProtectedRolesChanged::dispatch($user->id, $protected['added'], [], null);
            }
        });

        $this->info("Role {$role->value} granted to {$user->email}.");

        return self::SUCCESS;
    }
}
