<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (owner decision, FULL tier, security review, 2026-11-23). Target: tests/Security/Identity/.
 * Rule: an account WITHOUT an employee record may hold only `system_admin`.
 *  - PUT users/{id}/roles: any role other than system_admin (hr, storekeeper, employee, …) on a no-employee account →
 *    422 on `roles` (a generic roles error), the roles unchanged and nothing audited; [system_admin] alone stays allowed;
 *  - accounts WITH an employee record keep the existing rules (guard);
 *  - the server path refuses it too: `identity:grant-role <email> <role>` fails for any role but system_admin on a
 *    no-employee account (the executive seats ceo / deputy_ceo included), and nothing changes.
 * Already enforced at HEAD (guards, untagged): every refusal answers "Only the system admin role may be held by an
 * account without an employee record." on the API and the grant-role command.
 */

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

function neRoles(User $u): array
{
    return $u->fresh()->getRoleNames()->map(fn ($r): string => (string) $r)->sort()->values()->all();
}

function nePut(User $actor, User $target, array $roles): int
{
    app('auth')->forgetGuards();
    Sanctum::actingAs($actor->fresh());
    DB::beginTransaction();
    try {
        $s = test()->putJson("/api/v1/users/{$target->id}/roles", ['roles' => $roles])->status();
        DB::commit();
    } catch (Throwable $e) {
        DB::rollBack();

        throw $e;
    }

    return $s;
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-23 10:00:00');
    $this->w = CoreWorld::build();
    $this->bare = User::factory()->create(['email' => 'no-employee@example.test']); // no employee record, no role
    expect($this->bare->employee_id)->toBeNull('setup: the account has an employee record');
});

it('NO-EMPLOYEE ACCOUNT: only system_admin; hr, storekeeper or employee via PUT users/{id}/roles → 422, roles unchanged, nothing audited', function () {
    $fail = [];
    foreach ([['ceo', ['hr']], ['ceo', ['system_admin', 'hr']], ['hr', ['storekeeper']], ['ceo', ['storekeeper']], ['ceo', ['employee']]] as [$who, $roles]) {
        $before = neRoles($this->bare);
        $audits = DB::table('audit_logs')->where('subject_id', $this->bare->id)->count();
        app('auth')->forgetGuards();
        Sanctum::actingAs($this->w->{$who}->fresh());
        $r = test()->putJson("/api/v1/users/{$this->bare->id}/roles", ['roles' => $roles]);
        if ($r->status() !== 422 || ! array_key_exists('roles', (array) $r->json('errors'))) {
            $fail[] = "{$who} → ".json_encode($roles).": {$r->status()} (expected 422 on roles)";
        }
        if (neRoles($this->bare) !== $before) {
            $fail[] = "{$who} → ".json_encode($roles).': the roles changed to '.json_encode(neRoles($this->bare));
        }
        if (DB::table('audit_logs')->where('subject_id', $this->bare->id)->count() !== $audits) {
            $fail[] = "{$who} → ".json_encode($roles).': a refused change was audited';
        }
    }
    expect($fail)->toBe([], "NO-EMPLOYEE:\n".implode("\n", $fail));
    expect(nePut($this->w->ceo, $this->bare, ['system_admin']))->toBe(200, 'NO-EMPLOYEE: system_admin alone is refused')
        ->and(neRoles($this->bare))->toBe(['system_admin']);
});

it('NO-EMPLOYEE ACCOUNT guard: an account WITH an employee record keeps the existing rules (the CEO grants hr)', function () {
    expect(nePut($this->w->ceo, $this->w->opsWorker, ['employee', 'hr']))->toBe(200)
        ->and(neRoles($this->w->opsWorker))->toContain('hr');
});

it('NO-EMPLOYEE ACCOUNT: identity:grant-role refuses every role but system_admin (the seats included), changing nothing', function () {
    $fail = [];
    $this->w->ceo->removeRole('ceo'); // a free seat, so only the no-employee rule can refuse it
    $this->w->deputy->removeRole('deputy_ceo');
    foreach (['hr', 'storekeeper', 'ceo', 'deputy_ceo', 'employee'] as $role) {
        $code = Artisan::call('identity:grant-role', ['email' => 'no-employee@example.test', 'role' => $role]);
        if ($code === 0) {
            $fail[] = "{$role}: the command succeeded";
        }
        if (neRoles($this->bare) !== []) {
            $fail[] = "{$role}: the account now holds ".json_encode(neRoles($this->bare));
        }
    }
    expect($fail)->toBe([], "NO-EMPLOYEE (command):\n".implode("\n", $fail));
});
