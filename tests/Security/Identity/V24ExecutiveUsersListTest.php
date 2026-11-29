<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (decision V24, FULL tier, security review, 2026-11-23). Target: tests/Security/Identity/.
 * `GET users` (the account list) becomes readable by the CEO and the Deputy CEO, READ-ONLY:
 *  - CEO and Deputy → 200; no row carries a secret field anywhere in the JSON (password / hash, remember token, API or
 *    refresh tokens, reset tokens, temporary passwords, 2FA / OTP secrets); the flags `must_change_password` and
 *    `abilities.temporary_password` are not secrets;
 *  - everyone else as today: HR (both members) and the system admin 200; employee and department head 403;
 *  - still read-only: the Deputy cannot grant roles (PUT users/{id}/roles: V6 / V8 CEO-only), create accounts or change
 *    a role's permissions; the CEO's existing powers are unchanged;
 *  - search / filters never widen the list (a filtered result is a subset of the unfiltered one).
 * DECIDED (2026-11-23): CEO / Deputy rows are exactly {id, view: "executive", email, is_active, last_login_at, roles,
 * abilities, name, employee: {id, employee_number} | null} (never must_change_password or created_at); the scope is every
 * account; one's own row has every ability false; the Deputy's `roles` ability is always false.
 * Tagged: fails today (CEO and Deputy get 403). The read-only test already holds (an untagged guard).
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

function v24Get(User $u, array $query = []): TestResponse
{
    app('auth')->forgetGuards();
    Sanctum::actingAs($u->fresh());

    return test()->getJson('/api/v1/users?'.http_build_query([...$query, 'per_page' => 100]));
}

/** @return list<string> secret-looking keys or values anywhere in $data */
function v24Secrets(mixed $data, string $path = '$'): array
{
    $found = [];
    if (is_array($data)) {
        foreach ($data as $k => $v) {
            $key = (string) $k;
            if (! in_array($key, ['must_change_password', 'temporary_password'], true)
                && preg_match('/password|remember|token|secret|two_factor|2fa|otp|refresh|recovery/i', $key) === 1) {
                $found[] = "{$path}.{$key}";
            }
            array_push($found, ...v24Secrets($v, "{$path}.{$key}"));
        }
    } elseif (is_string($data) && preg_match('/^\$(2y|argon2)/', $data) === 1) {
        $found[] = "{$path} holds a password hash";
    }

    return $found;
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-23 10:00:00');
    $this->w = CoreWorld::build();
});

it('V24: the CEO and the Deputy read the account list (200) with no secret field anywhere', function () {
    foreach (['ceo', 'deputy'] as $who) {
        $r = v24Get($this->w->{$who});
        expect($r->status())->toBe(200, "V24: {$who} cannot read the account list ({$r->status()})");
        expect($r->json('data'))->not->toBeEmpty();
        expect(v24Secrets($r->json()))->toBe([], "V24: {$who}'s list carries secrets");
    }
});

it('V24 guard: everyone else is unchanged (HR and the system admin 200; employee and head 403)', function () {
    foreach (['hr' => 200, 'admin' => 200, 'sysadmin' => 200, 'employee' => 403, 'itManager' => 403, 'opsWorker' => 403] as $who => $want) {
        expect(v24Get($this->w->{$who})->status())->toBe($want, "V24: {$who}");
    }
    expect(v24Secrets(v24Get($this->w->hr)->json()))->toBe([], 'V24: HR\'s list carries secrets');
});

it('V24: the Deputy stays read-only: no role grant, no account creation, no role permission change; the CEO keeps its powers', function () {
    $target = $this->w->opsWorker;
    $before = $target->fresh()->getRoleNames()->sort()->values()->all();
    app('auth')->forgetGuards();
    Sanctum::actingAs($this->w->deputy->fresh());
    DB::beginTransaction();
    try {
        $grant = test()->putJson("/api/v1/users/{$target->id}/roles", ['roles' => ['employee', 'hr']])->status();
        $create = test()->postJson('/api/v1/users', ['name' => 'X', 'email' => 'v24@example.test'])->status();
        $roleId = DB::table('roles')->where('name', 'storekeeper')->value('id');
        $perms = test()->putJson("/api/v1/roles/{$roleId}/permissions", ['permissions' => ['store.view_all']])->status();
        DB::commit();
    } catch (Throwable $e) {
        DB::rollBack();

        throw $e;
    }
    expect($grant)->toBeIn([403, 404, 422], 'V24: the Deputy granted a role')
        ->and($create)->toBeIn([403, 404, 422], 'V24: the Deputy created an account')
        ->and($perms)->toBeIn([403, 404, 422], 'V24: the Deputy changed a role\'s permissions')
        ->and($target->fresh()->getRoleNames()->sort()->values()->all())->toBe($before)
        ->and(DB::table('users')->where('email', 'v24@example.test')->exists())->toBeFalse();
    app('auth')->forgetGuards();
    Sanctum::actingAs($this->w->ceo->fresh());
    expect(test()->putJson("/api/v1/users/{$target->id}/roles", ['roles' => ['employee', 'hr']])->status())->toBe(200, 'V24: the CEO lost the power to grant hr');
});

it('V24: search and filters never widen the CEO\'s or the Deputy\'s list', function () {
    foreach (['ceo', 'deputy'] as $who) {
        $all = collect((array) v24Get($this->w->{$who})->json('data'))->pluck('id')->all();
        expect($all)->not->toBeEmpty("V24: {$who} has no list");
        foreach ([['search' => 'a'], ['role' => 'hr'], ['is_active' => 1], ['search' => $this->w->employee->email]] as $q) {
            $ids = collect((array) v24Get($this->w->{$who}, $q)->json('data'))->pluck('id')->all();
            expect(array_values(array_diff($ids, $all)))->toBe([], "V24: {$who}'s list widens with ".json_encode($q));
        }
    }
});

it('V24 (decided): CEO / Deputy rows have exactly the executive shape, cover every account, own abilities all false, the Deputy never `roles`', function () {
    $fail = [];
    // V48: the CEO manages accounts, so it reads the full view; the Deputy keeps the executive shape.
    foreach (['deputy'] as $who) {
        $u = $this->w->{$who};
        $rows = collect((array) v24Get($u)->json('data'));
        if ($rows->count() !== DB::table('users')->count()) {
            $fail[] = "{$who}: lists {$rows->count()} of ".DB::table('users')->count().' accounts';
        }
        foreach ($rows as $row) {
            $keys = array_keys($row);
            sort($keys);
            if ($keys !== ['abilities', 'email', 'employee', 'id', 'is_active', 'last_login_at', 'name', 'roles', 'view'] || ($row['view'] ?? null) !== 'executive') {
                $fail[] = "{$who}: a row has ".json_encode($keys).' view='.json_encode($row['view'] ?? null);

                break;
            }
            if (is_array($row['employee'])) {
                $ek = array_keys($row['employee']);
                sort($ek);
                if ($ek !== ['employee_number', 'id']) {
                    $fail[] = "{$who}: employee carries ".json_encode($ek);
                }
            }
            if ($row['id'] === $u->id && in_array(true, (array) $row['abilities'], true)) {
                $fail[] = "{$who}: its own row has an ability";
            }
            if ($who === 'deputy' && ($row['abilities']['roles'] ?? false) === true) {
                $fail[] = 'deputy: a `roles` ability is true';
            }
        }
    }
    expect($fail)->toBe([], "V24:\n".implode("\n", $fail));
});

it('V24 probes: no query parameter switches an executive to the full view; a revoked executive loses the list at once; the page is capped', function () {
    foreach ([['view' => 'full'], ['include' => 'employee,sessions'], ['fields' => 'password,must_change_password']] as $q) {
        foreach ((array) v24Get($this->w->deputy, $q)->json('data') as $row) {
            expect($row['view'] ?? null)->toBe('executive', 'V24: '.json_encode($q).' switched the view')
                ->and(array_key_exists('must_change_password', $row) || array_key_exists('created_at', $row))->toBeFalse('V24: '.json_encode($q).' widened the row');
        }
    }
    $this->w->deputy->removeRole('deputy_ceo');
    expect(v24Get($this->w->deputy)->status())->toBe(403, 'V24: a former Deputy still lists accounts');
    User::factory()->count(120)->create();
    app('auth')->forgetGuards();
    Sanctum::actingAs($this->w->ceo->fresh());
    expect(count((array) test()->getJson('/api/v1/users?per_page=1000')->json('data')))->toBeLessThanOrEqual(100, 'V24: per_page is not capped');
});
