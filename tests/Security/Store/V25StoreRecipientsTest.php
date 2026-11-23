<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (owner decision V25, FULL tier, security review, 2026-11-23). Target: tests/Security/Store/.
 * A minimal lookup for the storekeeper's handover picker: GET /api/v1/store/recipients?search=
 *  - who (DECIDED 2026-11-23): `store.handover` or `custody.manage` holders only (the storekeeper; NOT HR by role);
 *    employee, department head, HR, CEO, Deputy, system admin → 403; a plain {data: […]} (≤ 50 rows, no meta); the
 *    caller's own record excluded; the name in the request language;
 *  - rows are EXACTLY {id, name, employee_number, department: {id, name}} (no email, phone, salary, user id, roles,
 *    status…);
 *  - ACTIVE employees only: a terminated employee never appears, not even searched by its exact number or name;
 *  - search matches the name or the employee number only (an email or phone finds nothing);
 *  - the page is capped (at most 50 rows, whatever per_page asks).
 * Tagged: fails today (no route).
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

function v25Get(User $u, array $query = []): TestResponse
{
    app('auth')->forgetGuards();
    Sanctum::actingAs($u->fresh());

    return test()->getJson('/api/v1/store/recipients?'.http_build_query($query));
}

/** @return list<string> */
function v25Ids(TestResponse $r): array
{
    return collect((array) $r->json('data'))->pluck('id')->all();
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-23 10:00:00');
    $this->w = CoreWorld::build();
    $this->keeper = CoreWorld::user($this->w->ops, ['storekeeper']);
    $this->gone = Employee::factory()->inDepartment($this->w->it)->create(['full_name_ar' => 'V25GONE موظف سابق', 'status' => EmployeeStatus::Terminated, 'terminated_at' => '2026-10-01']);
    $this->w->colleague->employee->forceFill(['phone' => '07702223344', 'full_name_ar' => 'V25NAME زميل'])->save();
});

it('V25: only the storekeeper uses the picker; employee, head, HR, CEO, Deputy and the system admin get 403', function () {
    expect(v25Get($this->keeper)->status())->toBe(200, 'V25: the storekeeper cannot use the picker');
    foreach (['employee', 'itManager', 'hr', 'ceo', 'deputy', 'sysadmin'] as $who) {
        expect(v25Get($this->w->{$who})->status())->toBe(403, "V25: {$who} used the picker");
    }
});

it('V25: rows are exactly {id, name, employee_number, department: {id, name}}', function () {
    $r = v25Get($this->keeper, ['search' => 'V25NAME']);
    expect($r->status())->toBe(200)->and($r->json('data'))->not->toBeEmpty();
    foreach ((array) $r->json('data') as $row) {
        $keys = array_keys($row);
        sort($keys);
        $dept = array_keys((array) ($row['department'] ?? []));
        sort($dept);
        expect($keys)->toBe(['department', 'employee_number', 'id', 'name'], 'V25: a row carries '.json_encode($keys))
            ->and($dept)->toBe(['id', 'name'], 'V25: the department carries '.json_encode($dept));
    }
});

it('V25: active employees only (never a terminated one, even searched exactly); search by name or number only', function () {
    foreach ([[], ['search' => (string) $this->gone->employee_number], ['search' => 'V25GONE']] as $q) {
        $r = v25Get($this->keeper, $q);
        expect($r->status())->toBe(200)->and(in_array($this->gone->id, v25Ids($r), true))->toBeFalse('V25: a terminated employee is offered with '.json_encode($q));
    }
    $colleague = $this->w->colleague->employee->fresh();
    expect(in_array($colleague->id, v25Ids(v25Get($this->keeper, ['search' => (string) $colleague->employee_number])), true))->toBeTrue('V25: search by number does not work');
    foreach (['phone' => '07702223344', 'email' => (string) $colleague->email] as $what => $needle) {
        expect(in_array($colleague->id, v25Ids(v25Get($this->keeper, ['search' => $needle])), true))->toBeFalse("V25: search by {$what} finds the employee");
    }
});

it('V25: the page is capped at 50 rows whatever per_page asks', function () {
    Employee::factory()->count(60)->inDepartment($this->w->ops)->create();
    $r = v25Get($this->keeper, ['per_page' => 500]);
    expect($r->status() === 422 || ($r->status() === 200 && count((array) $r->json('data')) <= 50))
        ->toBeTrue('V25: per_page=500 returned '.count((array) $r->json('data')).' rows ('.$r->status().')');
    expect(count((array) v25Get($this->keeper)->json('data')))->toBeLessThanOrEqual(50);
});

it('V25 (decided): a plain {data} without meta; the caller\'s own record excluded; the name in the request language', function () {
    $r = v25Get($this->keeper, ['search' => 'V25NAME']);
    expect(array_keys((array) $r->json()))->toBe(['data'], 'V25: the answer carries more than data');
    expect(in_array($this->keeper->employee_id, v25Ids(v25Get($this->keeper, ['per_page' => 50])), true))->toBeFalse('V25: the storekeeper is offered itself');
    $colleague = $this->w->colleague->employee->fresh();
    app('auth')->forgetGuards();
    Sanctum::actingAs($this->keeper->fresh());
    $en = test()->withHeaders(['Accept-Language' => 'en'])->getJson('/api/v1/store/recipients?search='.$colleague->employee_number);
    expect(collect((array) $en->json('data'))->firstWhere('id', $colleague->id)['name'] ?? null)->toBe($colleague->full_name_en ?? $colleague->full_name_ar);
});

it('V25 probes: a soft-deleted employee never appears; LIKE wildcards are literal; an HR member holding custody.manage may use it (rule by permission)', function () {
    $deleted = Employee::factory()->inDepartment($this->w->it)->create(['full_name_ar' => 'V25DELETED محذوف']);
    $deleted->delete();
    expect(in_array($deleted->id, v25Ids(v25Get($this->keeper, ['search' => 'V25DELETED'])), true))->toBeFalse('V25: a soft-deleted employee is offered');
    foreach (['%', '_', '%%', '\\'] as $wild) {
        expect(count((array) v25Get($this->keeper, ['search' => $wild])->json('data')))->toBe(0, "V25: the wildcard «{$wild}» matches employees");
    }
    $this->w->hr->givePermissionTo('custody.manage');
    expect(v25Get($this->w->hr)->status())->toBe(200, 'V25: a custody.manage holder is refused (the rule is by permission, not role)');
});
