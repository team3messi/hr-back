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
 * V20: server-side role removal, so an executive seat can be moved (revoke from the old holder, then
 * `identity:grant-role` to the new one). Audited; a protected role's removal is announced to the CEO and the Deputy
 * CEO. The `employee` role belongs to the employee link and the last active system admin keeps theirs.
 */
final class RevokeRoleCommand extends Command
{
    protected $signature = 'identity:revoke-role {email : The account e-mail} {role : The role to remove}';

    protected $description = 'Remove a role from an account from the server (e.g. to move the CEO seat); audited';

    public function handle(AuditLogger $audit): int
    {
        $role = Role::tryFrom((string) $this->argument('role'));
        $user = User::query()->where('email', (string) $this->argument('email'))->first();

        if ($role === null || $role === Role::Employee) {
            $this->error('Unknown or not revocable role.');

            return self::FAILURE;
        }

        if (! $user instanceof User) {
            $this->error('No account with that e-mail.');

            return self::FAILURE;
        }

        $result = DB::transaction(function () use ($user, $role, $audit): string {
            $user = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $old = array_values(array_filter($user->getRoleNames()->all(), is_string(...)));

            if (! in_array($role->value, $old, true)) {
                return 'absent';
            }

            if ($role === Role::SystemAdmin && $user->is_active
                && User::query()->role(Role::SystemAdmin->value)->where('is_active', true)->lockForUpdate()->pluck('id')->reject(fn (string $id): bool => $id === $user->id)->isEmpty()) {
                return 'last_admin';
            }

            $user->removeRole($role->value);
            $new = array_values(array_diff($old, [$role->value]));
            sort($old);
            sort($new);

            $audit->record(AuditAction::RolesChanged, $user, old: ['roles' => $old], new: ['roles' => $new], meta: ['via' => 'console']);

            $protected = RoleGrantGuard::protectedChanges($old, $new);

            if ($protected['removed'] !== []) {
                ProtectedRolesChanged::dispatch($user->id, [], $protected['removed'], null);
            }

            return 'removed';
        });

        if ($result === 'last_admin') {
            $this->error('The last active system administrator keeps the role.');

            return self::FAILURE;
        }

        $this->info($result === 'absent' ? "{$user->email} does not hold {$role->value}." : "Role {$role->value} removed from {$user->email}.");

        return self::SUCCESS;
    }
}
