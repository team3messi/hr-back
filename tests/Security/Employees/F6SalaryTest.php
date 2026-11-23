<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (F6 salary). Written from docs/DECISIONS.md / the API contract (docs/DECISIONS.md) and the decisions C5 only.
 * Contract: contracts.salary (string decimal "1500000.00" or null), employees.current_salary (from the active contract).
 * Readable by the employee (own) and HR (employees.view_financial) only; for every other viewer the keys are ABSENT
 * (not null). Written by HR, never on their own contract (H-04). Sorting / filtering by salary for viewers who may not
 * see it → 422. The system admin sees "[hidden]" for salary values in the audit log (V11).
 * contract notes (contract silent on parameter names): sorting uses `sort=salary` / `sort=-salary`; filtering uses
 * `salary_min` / `salary_max`. Not covered (open questions): Q2 (HR's own salary with no other HR member), Q3 currency.
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Contract;
use Modules\Identity\Models\User;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build(); // hr, admin (a second hr), ceo, deputy, itManager (head of IT), employee (IT), sysadmin
    $this->keeper = CoreWorld::user($this->w->it, ['storekeeper']);
});

/** Another HR member (admin) gives $subject an active contract with a salary; returns the created contract id. */
function f6Contract($test, User $subject, string $salary = '1500000.00'): string
{
    Sanctum::actingAs($test->w->admin);
    $r = $test->postJson("/api/v1/employees/{$subject->employee_id}/contracts", ['type' => 'permanent', 'starts_on' => '2026-01-01', 'salary' => $salary]);
    expect($r->status())->toBe(201, 'setup: contract creation failed: '.$r->getContent());

    return (string) $r->json('data.id');
}

it('F6: HR (another member) writes a salary on a contract and reads it back as a string decimal', function () {
    $id = f6Contract($this, $this->w->employee);

    Sanctum::actingAs($this->w->admin);
    expect(collect($this->getJson("/api/v1/employees/{$this->w->employee->employee_id}/contracts")->assertOk()->json('data'))->firstWhere('id', $id)['salary'] ?? null)
        ->toBe('1500000.00');
    $this->patchJson("/api/v1/contracts/{$id}", ['salary' => '1750000.00'])->assertOk()->assertJsonPath('data.salary', '1750000.00');
});

it('F6: an HR member can never write the salary of their own contract; another HR member can', function () {
    $own = f6Contract($this, $this->w->hr); // created by admin for hr

    Sanctum::actingAs($this->w->hr);
    $this->patchJson("/api/v1/contracts/{$own}", ['salary' => '9900000.00'])->assertForbidden();
    expect((string) DB::table('contracts')->where('id', $own)->value('salary'))->toBe('1500000.00');

    Sanctum::actingAs($this->w->admin);
    $this->patchJson("/api/v1/contracts/{$own}", ['salary' => '1600000.00'])->assertOk()->assertJsonPath('data.salary', '1600000.00');
});

it('F6: current_salary is shown to HR and to the employee, and ABSENT for the head, CEO, Deputy, system admin and storekeeper', function () {
    f6Contract($this, $this->w->employee);
    $url = "/api/v1/employees/{$this->w->employee->employee_id}";

    foreach (['admin' => $this->w->admin, 'own' => $this->w->employee] as $who => $viewer) {
        Sanctum::actingAs($viewer);
        expect($this->getJson($who === 'own' ? '/api/v1/me/profile' : $url)->assertOk()->json('data.current_salary'))->toBe('1500000.00', "F6: {$who} can't read current_salary");
    }
    foreach (['head' => $this->w->itManager, 'ceo' => $this->w->ceo, 'deputy' => $this->w->deputy, 'sysadmin' => $this->w->sysadmin, 'storekeeper' => $this->keeper] as $who => $viewer) {
        Sanctum::actingAs($viewer);
        $r = $this->getJson($url);
        if ($r->status() === 200) {
            expect(array_key_exists('current_salary', (array) $r->json('data')))->toBeFalse("F6: current_salary key present for {$who}");
            expect(str_contains($r->getContent(), '1500000'))->toBeFalse("F6: the salary value leaks to {$who}");
        }
    }
});

it('F6: contract salary is shown only to HR and the employee in the employee\'s contract list and the all-contracts list', function () {
    $id = f6Contract($this, $this->w->employee);
    $list = "/api/v1/employees/{$this->w->employee->employee_id}/contracts";

    Sanctum::actingAs($this->w->employee);
    expect(collect($this->getJson($list)->assertOk()->json('data'))->firstWhere('id', $id)['salary'] ?? null)->toBe('1500000.00');
    Sanctum::actingAs($this->w->admin);
    expect(collect($this->getJson('/api/v1/contracts')->assertOk()->json('data'))->firstWhere('id', $id)['salary'] ?? null)->toBe('1500000.00');

    foreach (['head' => $this->w->itManager, 'ceo' => $this->w->ceo, 'deputy' => $this->w->deputy, 'sysadmin' => $this->w->sysadmin, 'storekeeper' => $this->keeper] as $who => $viewer) {
        Sanctum::actingAs($viewer);
        foreach ([$list, '/api/v1/contracts'] as $url) {
            $r = $this->getJson($url);
            expect(str_contains($r->getContent(), '1500000'))->toBeFalse("F6: {$who} reads the salary through {$url}");
            if ($r->status() === 200) {
                foreach ((array) $r->json('data') as $row) {
                    expect(array_key_exists('salary', (array) $row))->toBeFalse("F6: salary key present for {$who} on {$url}");
                }
            }
        }
    }
});

it('F6: sorting or filtering by salary is refused (422) for viewers who may not see it, allowed for HR', function () {
    f6Contract($this, $this->w->employee);
    $probes = ['/api/v1/employees?sort=salary', '/api/v1/employees?sort=-salary', '/api/v1/employees?salary_min=1', '/api/v1/contracts?sort=salary'];

    foreach (['head' => $this->w->itManager, 'ceo' => $this->w->ceo, 'deputy' => $this->w->deputy] as $who => $viewer) {
        Sanctum::actingAs($viewer);
        foreach (array_slice($probes, 0, 3) as $url) {
            expect($this->getJson($url)->status())->toBe(422, "F6: {$who} may sort/filter by salary via {$url}");
        }
    }
    Sanctum::actingAs($this->w->admin);
    foreach ($probes as $url) {
        expect($this->getJson($url)->status())->toBe(200, "F6: HR can't sort/filter by salary via {$url}");
    }
});

it('F6: salary values in the audit log are "[hidden]" for the system admin and visible to HR', function () {
    $id = f6Contract($this, $this->w->employee);
    Sanctum::actingAs($this->w->admin);
    $this->patchJson("/api/v1/contracts/{$id}", ['salary' => '1750000.00'])->assertOk();

    Sanctum::actingAs($this->w->sysadmin);
    $rows = collect($this->getJson("/api/v1/audit-logs?subject_id={$id}")->assertOk()->json('data'));
    expect($rows)->not->toBeEmpty()
        ->and(str_contains(json_encode($rows->all()) ?: '', '1750000'))->toBeFalse('F6: the system admin reads the salary in the audit log')
        ->and($rows->contains(fn (array $r): bool => ($r['new_values']['salary'] ?? null) === '[hidden]'))->toBeTrue('F6: no "[hidden]" salary value for the system admin');

    Sanctum::actingAs($this->w->hr);
    $hrRows = collect($this->getJson("/api/v1/audit-logs?subject_id={$id}")->assertOk()->json('data'));
    expect(str_contains(json_encode($hrRows->all()) ?: '', '1750000'))->toBeTrue('F6: HR can\'t read the salary change in the audit log');
});

it('F6 guard: renewal notifications never carry a salary value', function () {
    $c = Contract::factory()->create(['employee_id' => $this->w->employee->employee_id, 'ends_on' => '2026-12-15']);
    if (DB::getSchemaBuilder()->hasColumn('contracts', 'salary')) {
        DB::table('contracts')->where('id', $c->id)->update(['salary' => '1500000.00']);
    }
    $this->artisan('contracts:renewal-alerts')->assertSuccessful();

    expect(str_contains(DB::table('notifications')->get()->toJson(), '1500000'))->toBeFalse();
});

/*
 * Q2 (owner, DECIDED): an HR member's own salary is edited by another HR member; ONLY when no other HR member is active
 * may the CEO or the Deputy edit it (they still can't read any other salary).
 */
it('F6 Q2 guard: the CEO / Deputy can\'t edit an HR member\'s salary while another HR member is active', function () {
    $own = f6Contract($this, $this->w->hr); // admin is active

    foreach (['ceo' => $this->w->ceo, 'deputy' => $this->w->deputy] as $who => $viewer) {
        Sanctum::actingAs($viewer);
        expect($this->patchJson("/api/v1/contracts/{$own}", ['salary' => '2000000.00'])->status())->toBe(403, "F6 Q2: {$who} edited the salary while another HR member is active");
    }
});

it('F6 Q2: with no other active HR member, the CEO or the Deputy may edit an HR member\'s salary, and still never read salaries', function () {
    $own = f6Contract($this, $this->w->hr);
    $other = f6Contract($this, $this->w->employee);
    $this->w->admin->update(['is_active' => false]); // hr is now the only active HR member

    Sanctum::actingAs($this->w->ceo);
    $r = $this->patchJson("/api/v1/contracts/{$own}", ['salary' => '2000000.00']);
    expect($r->status())->toBe(200)
        ->and(array_key_exists('salary', (array) $r->json('data')))->toBeFalse('F6 Q2: the CEO reads the salary in the update response');
    expect((string) DB::table('contracts')->where('id', $own)->value('salary'))->toBe('2000000.00');

    Sanctum::actingAs($this->w->deputy);
    $this->patchJson("/api/v1/contracts/{$own}", ['salary' => '2100000.00'])->assertOk();
    $this->patchJson("/api/v1/contracts/{$other}", ['salary' => '1.00'])->assertForbidden(); // only an HR member's own contract
    $read = $this->getJson("/api/v1/employees/{$this->w->hr->employee_id}");
    expect(str_contains($read->getContent(), '2100000'))->toBeFalse('F6 Q2: the Deputy reads the salary');
});

/* Q3 (owner, DECIDED): IQD only, numeric(12,2), no currency column. */
it('F6 Q3: contracts.salary is numeric(12,2) and there is no currency column', function () {
    $col = DB::selectOne("SELECT data_type, numeric_precision, numeric_scale FROM information_schema.columns WHERE table_name = 'contracts' AND column_name = 'salary'");
    expect($col)->not->toBeNull('F6 Q3: contracts.salary does not exist')
        ->and($col->data_type ?? null)->toBe('numeric')
        ->and((int) ($col->numeric_precision ?? 0))->toBe(12)
        ->and((int) ($col->numeric_scale ?? 0))->toBe(2)
        ->and(DB::getSchemaBuilder()->hasColumn('contracts', 'salary_currency'))->toBeFalse();
});
