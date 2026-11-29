<?php

declare(strict_types=1);

/*
 * SECURITY SPEC / GUARDS (decision V8, with V1, V6, V20, V21, V26; security review, 2026-11-24, V8 mapping task).
 * V48 (client decision) superseded V8 / V21 / H-02: the active CEO AND the active system admin change every permission and
 * every protected role, the executive roles and the seat-bound permissions included. Still pinned here: nobody changes
 * their own roles, nobody edits the permissions of a role they hold, roles.manage stays on system_admin, one holder per
 * seat, and nobody else (HR, the Deputy, employees) reaches any of it.
 * This file fills the gaps found when mapping V8 to tests/Security (other V8 rules are pinned in Identity/*, Correspondence,
 * Recruitment and StoreImport access tests). Every check asserts both the status and that nothing changed.
 * World: tests/Feature/Complaints/Core/Support/CoreWorld.php (+ a storekeeper).
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Spatie\Permission\Models\Role as SpatieRole;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-24 10:00:00');
    $this->w = CoreWorld::build();
    $this->keeper = CoreWorld::user($this->w->ops, ['storekeeper']);
});

/** @return list<string> */
function v8Perms(string $role): array
{
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $names = SpatieRole::findByName($role, 'web')->permissions()->pluck('name')->sort()->values()->all();

    return array_values($names);
}

function v8Put(User $actor, string $role, array $permissions): int
{
    app('auth')->forgetGuards();
    Sanctum::actingAs($actor->fresh());
    $id = SpatieRole::findByName($role, 'web')->id;

    return test()->putJson("/api/v1/roles/{$id}/permissions", ['permissions' => array_values($permissions)])->status();
}

function v8Roles(User $actor, User $target, array $roles): int
{
    app('auth')->forgetGuards();
    Sanctum::actingAs($actor->fresh());

    return test()->putJson("/api/v1/users/{$target->id}/roles", ['roles' => $roles])->status();
}

/** @return list<string> */
function v8UserRoles(User $u): array
{
    $names = $u->fresh()->getRoleNames()->sort()->values()->all();

    return array_values($names);
}

/** An ordinary permission (not sensitive, not seat-bound) that $role does not have yet. */
function v8OrdinaryMissing(string $role): string
{
    foreach (Permission::cases() as $p) {
        if (! $p->isSensitive() && ! in_array($p->value, Permission::SEAT_BOUND, true) && ! in_array($p->value, v8Perms($role), true)) {
            return $p->value;
        }
    }
    throw new LogicException("setup: no ordinary permission missing from {$role}");
}

describe('V8 (1): who may change role permissions', function () {
    it('only the system admin (roles.manage) and the active CEO reach the endpoint; everyone else 403, nothing changes', function () {
        $before = v8Perms('storekeeper');
        $add = [...$before, v8OrdinaryMissing('storekeeper')];
        foreach (['employee' => $this->w->employee, 'hr' => $this->w->hr, 'deputy' => $this->w->deputy, 'storekeeper' => $this->keeper, 'manager' => $this->w->itManager] as $label => $u) {
            expect(v8Put($u, 'storekeeper', $add))->toBe(403, "V8 (1): {$label} reached the role-permission endpoint")
                ->and(v8Perms('storekeeper'))->toBe($before, "V8 (1): {$label} changed the storekeeper role");
        }
        $this->w->ceo->forceFill(['is_active' => false])->save();
        expect(v8Put($this->w->ceo, 'storekeeper', $add))->toBeIn([401, 403], 'V8 (1): a disabled CEO reached the endpoint')
            ->and(v8Perms('storekeeper'))->toBe($before);
    });

    it('the system admin may add and remove an ORDINARY permission on a role it neither holds nor grants', function () {
        $before = v8Perms('storekeeper');
        $extra = v8OrdinaryMissing('storekeeper');
        expect(v8Put($this->w->sysadmin, 'storekeeper', [...$before, $extra]))->toBe(200, 'V8 (1): the system admin cannot edit ordinary permissions')
            ->and(v8Perms('storekeeper'))->toContain($extra);
        expect(v8Put($this->w->sysadmin, 'storekeeper', $before))->toBe(200)
            ->and(v8Perms('storekeeper'))->toBe($before);
    });
});

describe('V8 (2): sensitive permissions are CEO-only to add or remove', function () {
    it('pins the later additions to Permission::SENSITIVE', function () {
        $later = ['approval_chains.manage', 'attendance.manage', 'leave.record_any_date', 'delegations.manage', // V21
            'roles.grant_storekeeper', 'attendance.devices', 'organization.manage', 'clearance.manage', 'store.import',
            'custody.import_disputes.decide', 'correspondence.manage', 'recruitment.manage', 'training.manage'];
        foreach ($later as $name) {
            expect(Permission::from($name)->isSensitive())->toBeTrue("V8 (2): {$name} is no longer sensitive");
        }
    });

    it('the system admin AND the CEO can add and remove ANY sensitive permission (every one, on the hr role)', function () {
        $sensitive = array_values(array_filter(Permission::cases(), fn (Permission $p): bool => $p->isSensitive() && ! in_array($p->value, Permission::SEAT_BOUND, true)));
        expect(count($sensitive))->toBeGreaterThan(30, 'setup: too few sensitive permissions');
        $bad = [];
        foreach ($sensitive as $p) {
            $before = v8Perms('hr');
            $has = in_array($p->value, $before, true);
            $changed = $has ? array_values(array_diff($before, [$p->value])) : [...$before, $p->value];
            foreach (['system admin' => $this->w->sysadmin, 'CEO' => $this->w->ceo] as $label => $actor) {
                $status = v8Put($actor, 'hr', $changed);
                if ($status !== 200) {
                    $bad[] = "{$p->value}: the {$label} could not ".($has ? 'remove' : 'add')." it ({$status})";
                }
                v8Put($actor, 'hr', $before); // restore
            }
        }
        expect($bad)->toBe([], "V48:\n".implode("\n", $bad));
    });

    it('the system admin role: its own holder cannot edit it, the CEO can, and roles.manage always stays', function () {
        $before = v8Perms('system_admin');
        $extra = v8OrdinaryMissing('system_admin');
        expect(v8Put($this->w->sysadmin, 'system_admin', [...$before, $extra]))->toBe(403, 'V48: a holder edited their own role')
            ->and(v8Perms('system_admin'))->toBe($before);
        expect(v8Put($this->w->ceo, 'system_admin', array_values(array_diff($before, ['roles.manage']))))->toBeIn([403, 422], 'V8 (2): roles.manage was removed from system_admin')
            ->and(v8Perms('system_admin'))->toBe($before);
        expect(v8Put($this->w->ceo, 'system_admin', [...$before, $extra]))->toBe(200);
    });
});

describe('V8 (3): nobody changes their own roles', function () {
    it('the CEO, HR and the system admin cannot change their own roles (422/403), nothing changes', function () {
        $cases = [
            'ceo adds storekeeper' => [$this->w->ceo, fn (array $r) => [...$r, 'storekeeper']],
            'hr adds storekeeper' => [$this->w->hr, fn (array $r) => [...$r, 'storekeeper']],
            'hr drops hr' => [$this->w->hr, fn (array $r) => array_values(array_diff($r, ['hr']))],
            'system admin drops system_admin' => [$this->w->sysadmin, fn (array $r) => array_values(array_diff($r, ['system_admin']))],
            'system admin adds hr' => [$this->w->sysadmin, fn (array $r) => [...$r, 'hr']],
        ];
        foreach ($cases as $label => [$u, $change]) {
            $before = v8UserRoles($u);
            expect(v8Roles($u, $u, $change($before)))->toBeIn([403, 422], "V8 (3): {$label} on their own account")
                ->and(v8UserRoles($u))->toBe($before, "V8 (3): {$label} changed their own roles");
        }
    });
});

describe('V48 (4): protected roles by the CEO and the system admin; one holder per seat', function () {
    it('hr and system_admin are granted and revoked by the CEO and the system admin, nobody else', function () {
        $target = $this->w->opsWorker;
        foreach (['hr' => $this->w->hr, 'deputy' => $this->w->deputy] as $label => $actor) {
            foreach (['hr', 'system_admin'] as $role) {
                $before = v8UserRoles($target);
                expect(v8Roles($actor, $target, [...$before, $role]))->toBeIn([403, 422], "V48 (4): {$label} granted {$role}")
                    ->and(v8UserRoles($target))->toBe($before);
            }
        }
        $before = v8UserRoles($target);
        expect(v8Roles($this->w->sysadmin, $target, [...$before, 'hr']))->toBe(200, 'V48 (4): the system admin cannot grant hr')
            ->and(v8UserRoles($target))->toContain('hr');
        expect(v8Roles($this->w->ceo, $target, $before))->toBe(200, 'V48 (4): the CEO cannot revoke hr')
            ->and(v8UserRoles($target))->not->toContain('hr');
    });

    it('a seat already held is refused (one CEO, one Deputy), and nobody changes their own roles', function () {
        $target = $this->w->opsWorker;
        foreach (['ceo' => $this->w->ceo, 'system admin' => $this->w->sysadmin] as $label => $actor) {
            foreach (['ceo', 'deputy_ceo'] as $seat) {
                $before = v8UserRoles($target);
                expect(v8Roles($actor, $target, [...$before, $seat]))->toBeIn([403, 422], "V48 (4): {$label} took a seat that is held: {$seat}")
                    ->and(v8UserRoles($target))->toBe($before);
            }
        }
    });
});

describe('V48 (5): what the system admin may now do', function () {
    it('edits the employee and the executive roles, and grants storekeeper', function () {
        foreach (['employee', 'ceo', 'deputy_ceo'] as $role) {
            $before = v8Perms($role);
            $extra = v8OrdinaryMissing($role);
            expect(v8Put($this->w->sysadmin, $role, [...$before, $extra]))->toBe(200, "V48 (5): the system admin could not edit the {$role} role")
                ->and(v8Perms($role))->toContain($extra);
        }
        $before = v8UserRoles($this->w->opsWorker);
        expect(v8Roles($this->w->sysadmin, $this->w->opsWorker, [...$before, 'storekeeper']))->toBe(200, 'V48 (5): the system admin could not grant storekeeper');
    });
});

describe('V48 (6): the executive roles and the seat-bound permissions', function () {
    it('the CEO edits the deputy_ceo role but never the ceo role it holds', function () {
        $before = v8Perms('ceo');
        expect(v8Put($this->w->ceo, 'ceo', [...$before, v8OrdinaryMissing('ceo')]))->toBeIn([403, 422], 'V48 (6): the CEO edited their own role')
            ->and(v8Perms('ceo'))->toBe($before);
        $deputy = v8Perms('deputy_ceo');
        $extra = v8OrdinaryMissing('deputy_ceo');
        expect(v8Put($this->w->ceo, 'deputy_ceo', [...$deputy, $extra]))->toBe(200)
            ->and(v8Perms('deputy_ceo'))->toContain($extra);
    });

    it('a seat-bound permission can be moved by the CEO and the system admin, and by nobody else', function () {
        $p = Permission::WarningsDecide->value;
        $before = v8Perms('storekeeper');
        expect(v8Put($this->w->hr, 'storekeeper', [...$before, $p]))->toBe(403)
            ->and(v8Put($this->w->sysadmin, 'storekeeper', [...$before, $p]))->toBe(200)
            ->and(v8Perms('storekeeper'))->toContain($p)
            ->and(v8Put($this->w->ceo, 'storekeeper', $before))->toBe(200)
            ->and(v8Perms('storekeeper'))->not->toContain($p);
    });
});
