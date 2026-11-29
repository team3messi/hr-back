<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (decision 2026-11-22 on the M-5 observation). The CEO AND the Deputy CEO get a READ-ONLY
 * view (GET users/{id}, and their rows in GET users if they can list) of EXACTLY the accounts each of them may act on
 * under V6 / V7 (role grants, account status, temporary password), showing only: login, roles, active flag, last login.
 * Every other account stays 404 for them, including their own when V7 doesn't let them act on it.
 * Who may act on what (V6 / V7 / H-09 / H-20, as built):
 * - CEO: grants / removes roles on every other employee-linked account (hr, system_admin, storekeeper) and is the V7
 * actor for the Deputy, HR and system-admin accounts → sees every account except their own.
 * - Deputy: no role grants; V7 actor for the CEO, HR and system-admin accounts → sees only those.
 * SUPERSEDED IN PART BY V24 (owner, 2026-11-23): ONE executive shape everywhere (list and single view): {id, abilities,
 * view: "executive", name, email, is_active, last_login_at, roles, employee: {id, employee_number} | null}; the name and
 * the employee number are not secrets. DECIDED (list = show): the list AND the single view cover every account for an
 * active CEO / Deputy, read-only; the ACTIONS (abilities, endpoints) keep the V6 / V7 scope above. Still never: phone,
 * salary, sessions, tokens or any secret.
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
});

// Security review (A1, 2026-11-22): `view` is allowed as a constant discriminator and must then be exactly "executive".
const CEO_DEPUTY_VIEW_KEYS = ['id', 'abilities', 'view', 'name', 'email', 'is_active', 'last_login_at', 'roles', 'employee']; // V24

function cdvView($test, User $viewer, User $target): ?array
{
    Sanctum::actingAs($viewer->fresh());
    $r = $test->getJson("/api/v1/users/{$target->id}");
    if ($r->status() === 404) {
        return null;
    }
    expect($r->status())->toBe(200, "view of {$target->id}: {$r->status()}");

    return (array) $r->json('data');
}

it('CEO/Deputy account view (V24, list = show): every account opens read-only in the executive shape; actions keep the V6 / V7 scope', function () {
    $fail = [];
    // V48: the CEO manages accounts and reads the full view, so only the Deputy keeps the executive shape.
    foreach (['deputy' => ['ceo', 'hr', 'admin', 'sysadmin', 'employee', 'itManager', 'deputy']] as $viewer => $targets) {
        foreach ($targets as $target) {
            $data = cdvView($this, $this->w->{$viewer}, $this->w->{$target});
            if ($data === null || ($data['view'] ?? null) !== 'executive') {
                $fail[] = "{$viewer} → {$target}: ".($data === null ? '404' : 'view '.json_encode($data['view'] ?? null));

                continue;
            }
            $abilities = (array) ($data['abilities'] ?? []);
            if ($target === $viewer && in_array(true, $abilities, true)) {
                $fail[] = "{$viewer} → own account: an action is offered";
            }
            if ($viewer === 'deputy' && in_array($target, ['employee', 'itManager'], true) && in_array(true, $abilities, true)) {
                $fail[] = "deputy → {$target}: an action is offered outside V7 (".json_encode($abilities).')';
            }
            if ($viewer === 'deputy' && ($abilities['roles'] ?? false) === true) {
                $fail[] = "deputy → {$target}: the roles action is offered";
            }
        }
    }
    expect($fail)->toBe([], "V24 list = show:\n".implode("\n", $fail));
});

it('CEO/Deputy account view (V24 shape): login, name, roles, active flag, last login and {employee id, number} only', function () {
    foreach ([['deputy', 'hr'], ['deputy', 'ceo'], ['deputy', 'employee']] as [$viewer, $target]) {
        $data = cdvView($this, $this->w->{$viewer}, $this->w->{$target});
        expect($data)->not->toBeNull("{$viewer} can't view {$target}")
            ->and(array_diff(array_keys((array) $data), CEO_DEPUTY_VIEW_KEYS))->toBe([], "{$viewer} → {$target}: extra keys")
            ->and($data['view'] ?? 'executive')->toBe('executive', "{$viewer} → {$target}: view discriminator");
        if (is_array($data['employee'] ?? null)) {
            expect(array_diff(array_keys($data['employee']), ['id', 'employee_number']))->toBe([], "{$viewer} → {$target}: employee carries more than id / number");
        }
    }
});

it('CEO/Deputy account view guard (V24): list rows use the same executive shape (the list scope is pinned by V24)', function () {
    foreach (['deputy'] as $viewer) {
        Sanctum::actingAs($this->w->{$viewer}->fresh());
        $r = $this->getJson('/api/v1/users?per_page=100');
        expect($r->status())->toBe(200, "{$viewer} cannot list accounts (V24)");
        foreach ((array) $r->json('data') as $row) {
            expect(array_diff(array_keys((array) $row), CEO_DEPUTY_VIEW_KEYS))->toBe([], "{$viewer}'s list row has extra keys")
                ->and($row['view'] ?? null)->toBe('executive', "{$viewer}'s list row view discriminator");
        }
    }
});

it('CEO/Deputy account view guard: HR and the system admin keep their existing user views', function () {
    Sanctum::actingAs($this->w->hr);
    $this->getJson("/api/v1/users/{$this->w->employee->id}")->assertOk();
    Sanctum::actingAs($this->w->sysadmin);
    $this->getJson('/api/v1/users')->assertOk();
});
