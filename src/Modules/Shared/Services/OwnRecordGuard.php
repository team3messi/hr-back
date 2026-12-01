<?php

declare(strict_types=1);

namespace Modules\Shared\Services;

use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;

/**
 * Security audit G-10 / H-04 (owner decision): nobody changes their OWN records (leave balance, punches, contract,
 * custody, …). An HR member's records are changed by ANOTHER holder of the permission; when the target is an HR member
 * and no other active HR member exists, the CEO or the Deputy CEO may do it instead.
 */
final class OwnRecordGuard
{
    /** May $actor change a record of $employee that normally needs $permission? */
    public static function mayActOn(User $actor, Employee|string $employee, Permission $permission): bool
    {
        $employeeId = self::canonical($employee instanceof Employee ? $employee->id : $employee);

        if (! $actor->is_active) {
            return false;
        }

        if (self::isOwn($actor, $employeeId)) {
            self::markDenied();

            return false;
        }

        if ($actor->can($permission->value)) {
            return true;
        }

        return self::executiveFallback($actor, $employeeId);
    }

    /** The request attribute set when a refusal is about the caller's own record. */
    public const string DENIED = 'own_record_denied';

    /**
     * Notes that this request was refused (or would be) because the record is the caller's own. A 403 that ends the
     * request then says so, with code `own_record` (bootstrap/app.php), instead of the generic refusal. A request that
     * succeeds is unaffected: the same check also hides buttons (abilities) on ordinary reads.
     */
    public static function markDenied(): void
    {
        if (app()->bound('request')) {
            request()->attributes->set(self::DENIED, true);
        }
    }

    /** Ids are compared CANONICALLY (security audit re-verification: an upper-cased uuid is the same row). */
    public static function isOwn(User $actor, ?string $employeeId): bool
    {
        return $employeeId !== null && $actor->employee_id !== null && self::canonical($actor->employee_id) === self::canonical($employeeId);
    }

    /** Lower-cased, trimmed: PostgreSQL and the uuid validator accept any case for the same uuid. */
    public static function canonical(string $id): string
    {
        return strtolower(trim($id));
    }

    public static function same(?string $a, ?string $b): bool
    {
        return $a !== null && $b !== null && self::canonical($a) === self::canonical($b);
    }

    /** The CEO / Deputy CEO stand in only for an HR member's records, and only when no OTHER active HR member exists. */
    public static function executiveFallback(User $actor, string $employeeId): bool
    {
        if (! $actor->hasRole([Role::Ceo->value, Role::DeputyCeo->value])) {
            return false;
        }

        $target = User::query()->where('employee_id', $employeeId)->first();

        if (! $target instanceof User || ! $target->hasRole(Role::Hr->value)) {
            return false;
        }

        return ! User::query()
            ->role(Role::Hr->value)
            ->where('is_active', true)
            ->whereKeyNot($target->id)
            ->exists();
    }
}
