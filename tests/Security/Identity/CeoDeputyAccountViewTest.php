<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (Phase 10, owner decision 2026-11-22 on the M-5 observation). The CEO AND the Deputy CEO get a READ-ONLY
 * view (GET users/{id}, and their rows in GET users if they can list) of EXACTLY the accounts each of them may act on
 * under V6 / V7 (role grants, account status, temporary password), showing only: login, roles, active flag, last login.
 * Every other account stays 404 for them, including their own when V7 doesn't let them act on it.
 * Who may act on what (V6 / V7 / H-09 / H-20, as built):
 *  - CEO: grants / removes roles on every other employee-linked account (hr, system_admin, storekeeper) and is the V7
 *    actor for the Deputy, HR and system-admin accounts → sees every account except their own.
 *  - Deputy: no role grants; V7 actor for the CEO, HR and system-admin accounts → sees only those.
 * CONTRACT fixed here: the view's `data` keys ⊆ {id, login, email, roles, is_active, last_login_at, abilities}
 * (`email` or `login` = the login identifier); no employee record, name, phone, sessions or tokens.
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

// Auditor (A1, 2026-11-22): `view` is allowed as a constant discriminator and must then be exactly "executive".
const CEO_DEPUTY_VIEW_KEYS = ['id', 'login', 'email', 'roles', 'is_active', 'last_login_at', 'abilities', 'view'];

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

it('CEO/Deputy account view: each sees exactly the accounts they may act on; everything else is 404', function () {
    $expect = [
        'ceo' => ['deputy' => true, 'hr' => true, 'sysadmin' => true, 'employee' => true, 'itManager' => true, 'ceo' => false],
        'deputy' => ['ceo' => true, 'hr' => true, 'admin' => true, 'sysadmin' => true, 'employee' => false, 'itManager' => false, 'deputy' => false],
    ];
    foreach ($expect as $viewer => $targets) {
        foreach ($targets as $target => $visible) {
            $data = cdvView($this, $this->w->{$viewer}, $this->w->{$target});
            expect($data !== null)->toBe($visible, "{$viewer} → {$target}: expected ".($visible ? 'visible' : '404'));
        }
    }
});

it('CEO/Deputy account view: only login, roles, active flag and last login (no employee data)', function () {
    foreach ([['ceo', 'hr'], ['deputy', 'ceo'], ['ceo', 'employee']] as [$viewer, $target]) {
        $data = cdvView($this, $this->w->{$viewer}, $this->w->{$target});
        expect($data)->not->toBeNull("{$viewer} can't view {$target}")
            ->and(array_diff(array_keys((array) $data), CEO_DEPUTY_VIEW_KEYS))->toBe([], "{$viewer} → {$target}: extra keys")
            ->and($data['view'] ?? 'executive')->toBe('executive', "{$viewer} → {$target}: view discriminator");
    }
});

it('CEO/Deputy account view guard: list rows (if they can list) follow the same set and fields', function () {
    foreach (['ceo' => ['ceo'], 'deputy' => ['deputy', 'employee', 'itManager']] as $viewer => $hidden) {
        Sanctum::actingAs($this->w->{$viewer}->fresh());
        $r = $this->getJson('/api/v1/users?per_page=100');
        if ($r->status() !== 200) {
            continue; // listing is optional ("if they can list")
        }
        $ids = collect((array) $r->json('data'))->pluck('id')->all();
        foreach ($hidden as $who) {
            expect($ids)->not->toContain($this->w->{$who}->id, "{$viewer}'s user list shows {$who}");
        }
        foreach ((array) $r->json('data') as $row) {
            expect(array_diff(array_keys((array) $row), CEO_DEPUTY_VIEW_KEYS))->toBe([], "{$viewer}'s list row has extra keys")
                ->and($row['view'] ?? 'executive')->toBe('executive', "{$viewer}'s list row view discriminator");
        }
    }
});

it('CEO/Deputy account view guard: HR and the system admin keep their existing user views', function () {
    Sanctum::actingAs($this->w->hr);
    $this->getJson("/api/v1/users/{$this->w->employee->id}")->assertOk();
    Sanctum::actingAs($this->w->sysadmin);
    $this->getJson('/api/v1/users')->assertOk();
});
