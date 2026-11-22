<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (Phase 11 group 2, Q-D1 DECIDED + lead pin D5). Target: tests/Security/Dashboard/.
 * The dashboard is cached up to 60 s, keyed PER USER (never per role), and the cache is cleared IMMEDIATELY when that
 * user's roles, permissions or managed departments change; D5: a permission edit on a ROLE clears every holder, a
 * re-parent inside / into a head's subtree clears that head.
 * SAFE: with no time passing (no travel), the next GET dashboard after each change already follows the new rights:
 * every count widget == the total of its linked list as the viewer NOW (and the widget set follows the new roles).
 * Per user: two heads of different subtrees read their own numbers in the same second.
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;
use Spatie\Permission\Models\Role as SpatieRole;

require_once dirname(__DIR__).'/Exports/ExportsSupport.php';

/** @return array<string, array<string, mixed>> */
function dscWidgets(User $viewer): array
{
    Sanctum::actingAs($viewer->fresh());
    $r = test()->getJson('/api/v1/dashboard');
    expect($r->status())->toBe(200, 'DASH: GET dashboard answered '.$r->status());

    return collect((array) $r->json('data.widgets'))->keyBy('key')->all();
}

/** Every count widget equals its linked list as $viewer now (a 403 list means the widget must be gone). */
function dscAssertFresh(User $viewer, string $label): void
{
    foreach (dscWidgets($viewer) as $key => $w) {
        if (($w['kind'] ?? null) !== 'count' || ! is_string($w['link'] ?? null)) {
            continue;
        }
        Sanctum::actingAs($viewer->fresh());
        $r = test()->getJson($w['link']);
        expect($r->status())->toBe(200, "DASH cache ({$label}): {$key} still shown but its list {$w['link']} answers {$r->status()}")
            ->and((int) $w['value'])->toBe((int) $r->json('meta.total'), "DASH cache ({$label}): {$key} = {$w['value']} is stale, its list has ".$r->json('meta.total'));
    }
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->x = expWorld();
    $this->w = $this->x->w;
});

it('DASH cache: keyed per user: two heads of different subtrees read their own numbers in the same second', function () {
    $gm = $this->w->gmManager->fresh();
    $it = $this->w->itManager->fresh();
    dscWidgets($gm); // warm the GM head's entry first
    dscAssertFresh($it, 'IT head right after the GM head');
    dscAssertFresh($gm, 'GM head right after the IT head');
    expect(dscWidgets($gm)['team_present_today']['link'] ?? '')->not->toBe(dscWidgets($it)['team_present_today']['link'] ?? '');
});

it('DASH cache: a role change clears the user\'s entry at once (widget set and numbers)', function () {
    $user = $this->w->opsWorker->fresh();
    expect(array_key_exists('company_present_today', dscWidgets($user)))->toBeFalse();

    Sanctum::actingAs($this->w->ceo->fresh());
    $r = $this->putJson("/api/v1/users/{$user->id}/roles", ['roles' => ['employee', 'storekeeper']]);
    expect($r->status())->toBe(200, 'setup: role change answered '.$r->status().' '.$r->getContent());

    expect(array_key_exists('ready_to_hand_over', dscWidgets($user)))->toBeTrue('DASH cache: the new role\'s widgets are missing (stale entry)');
    dscAssertFresh($user, 'after a role change');
});

it('DASH cache: a direct permission change on the user clears the entry at once', function () {
    $user = $this->x->sk->fresh();
    dscWidgets($user);
    $user->givePermissionTo('leave.view_all');
    dscAssertFresh($user, 'after a direct permission grant');
    $user->revokePermissionTo('leave.view_all');
    dscAssertFresh($user, 'after a direct permission revoke');
});

it('DASH cache (D5a): a permission edit on a ROLE clears every holder of that role at once', function () {
    $sk = $this->x->sk->fresh();
    $before = dscWidgets($sk);
    expect($before)->not->toBe([]);

    $role = SpatieRole::findByName('storekeeper', 'web');
    $keep = $role->permissions->pluck('name')->reject(fn (string $p): bool => str_starts_with($p, 'custody.'))->values()->all();
    Sanctum::actingAs($this->w->ceo->fresh());
    $r = $this->putJson("/api/v1/roles/{$role->id}/permissions", ['permissions' => $keep]);
    expect($r->status())->toBe(200, 'setup: role permission edit answered '.$r->status().' '.$r->getContent());

    dscAssertFresh($sk, 'after the storekeeper role lost its custody permissions');
});

it('DASH cache: a manager change clears the old and the new head at once', function () {
    $old = $this->w->itManager->fresh();
    $new = $this->w->colleague->fresh();
    dscWidgets($old);
    dscWidgets($new);

    Sanctum::actingAs($this->w->hr->fresh());
    $r = $this->patchJson("/api/v1/departments/{$this->w->it->id}", ['manager_employee_id' => $new->employee_id]);
    expect($r->status())->toBe(200, 'setup: manager change answered '.$r->status().' '.$r->getContent());

    expect(array_key_exists('team_present_today', dscWidgets($old)))->toBeFalse('DASH cache: the former head still gets team widgets (stale entry)');
    expect(array_key_exists('team_present_today', dscWidgets($new)))->toBeTrue('DASH cache: the new head has no team widgets yet (stale entry)');
    dscAssertFresh($new, 'the new head');
});

it('DASH cache (D5b): a re-parent into a head\'s subtree clears that head at once', function () {
    $gm = $this->w->gmManager->fresh();
    dscWidgets($gm);

    Sanctum::actingAs($this->w->hr->fresh());
    $r = $this->patchJson("/api/v1/departments/{$this->w->ops->id}", ['parent_id' => $this->w->gm->id]);
    expect($r->status())->toBe(200, 'setup: re-parent answered '.$r->status().' '.$r->getContent());

    dscAssertFresh($gm, 'after OPS moved under GM');
});
