<?php

declare(strict_types=1);

namespace Modules\Dashboard\Services;

use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;

/**
 * Who is looking: the account types (D2/D3) and the facts the dashboard depends on. Their fingerprint is part of the
 * cache key (Q-D1), so a change of roles, permissions (direct or through a role), the viewer's department or the
 * departments they head (a manager change, a re-parent inside or into the subtree) is never served from a stale entry.
 */
final readonly class DashboardViewer
{
    /**
     * @param  list<string>  $roles
     * @param  list<string>  $topDepartments  the departments the viewer heads that are not inside another one they head
     * @param  list<string>  $subtree  every department the viewer heads, with their descendants
     */
    private function __construct(
        public User $user,
        public ?Employee $employee,
        public array $roles,
        public array $topDepartments,
        public array $subtree,
    ) {}

    public static function of(User $user): self
    {
        $employee = $user->employee_id === null ? null : Employee::query()->find($user->employee_id);
        $roles = $user->getRoleNames()->map(fn (mixed $r): string => (string) $r)->sort()->values()->all();
        $managed = $employee === null ? collect() : Department::query()->where('manager_employee_id', $employee->id)->get(['id', 'parent_id']);
        /** @var list<string> $managedIds */
        $managedIds = $managed->pluck('id')->all();
        $subtree = Department::subtreeIdsOf($managedIds);
        sort($subtree);
        $top = $managed->filter(fn (Department $d): bool => $d->parent_id === null || ! in_array($d->parent_id, $subtree, true))
            ->pluck('id')->sort()->values()->all();

        return new self($user, $employee, array_values($roles), array_values($top), $subtree);
    }

    public function isEmployee(): bool
    {
        return $this->employee !== null;
    }

    public function isHead(): bool
    {
        return $this->topDepartments !== [];
    }

    public function has(Role $role): bool
    {
        return in_array($role->value, $this->roles, true);
    }

    /** Everything the widget set and the linked lists' scope depend on, as one string. */
    public function fingerprint(): string
    {
        $permissions = $this->user->getAllPermissions()->pluck('name')->map(fn (mixed $p): string => (string) $p)->sort()->values()->all();

        return hash('sha256', (string) json_encode([
            $this->user->is_active,
            $this->roles,
            $permissions,
            $this->employee?->id,
            $this->employee?->department_id,
            $this->employee?->status,
            $this->topDepartments,
            $this->subtree,
        ]));
    }
}
