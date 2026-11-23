<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (frontend triage B2-2 / B3-4, owner-approved docs/FRONTEND_REQUESTS_TRIAGE.md, auditor 2, 2026-11-23).
 * Target: tests/Security/Frontend/. Written from the triage answer only (no worker code):
 *   GET /api/v1/employees/options?search= → rows {id, employee_number, name} of ACTIVE employees only, no other field;
 *   scoped to who the viewer may pick; throttled.
 * LEAD PINS (2026-11-23): a delegate can be ANY active employee, so the audience is HR, the CEO, the Deputy and every
 * department head: ALL active employees; `team=1` narrows to the head's managed subtree (the on-behalf picker, B3-4);
 * plain employees, the storekeeper and the system admin → 403.
 * ASSUMPTIONS: `search` matches the name or the employee number only: an email, phone or national id finds nothing (no
 * oracle);
 *  - throttled: 120 rapid calls in one minute reach a 429.
 * Tagged: fails today (the route does not exist: 404).
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

function b2Options(User $viewer, array $query = []): TestResponse
{
    app('auth')->forgetGuards();
    Sanctum::actingAs($viewer->fresh());

    return test()->getJson('/api/v1/employees/options?'.http_build_query([...$query, 'per_page' => 100]));
}

/** @return list<string> */
function b2Ids(TestResponse $r): array
{
    return array_values(array_map(fn (array $row): string => (string) $row['id'], (array) $r->json('data')));
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-23 10:00:00');
    $this->w = CoreWorld::build();
    $this->gone = Employee::factory()->inDepartment($this->w->it)->create(['status' => EmployeeStatus::Terminated, 'terminated_at' => '2026-10-01']);
    $this->w->colleague->employee->forceFill(['phone' => '07701234567', 'national_id_number' => 'NID-B2-SECRET'])->save();
});

it('B2-2: every row carries exactly id, employee_number and name; no other field', function () {
    $r = b2Options($this->w->hr);
    expect($r->status())->toBe(200, 'B2-2: GET employees/options answered '.$r->status());
    expect($r->json('data'))->not->toBeEmpty();
    foreach ((array) $r->json('data') as $row) {
        $keys = array_keys($row);
        sort($keys);
        expect($keys)->toBe(['employee_number', 'id', 'name'], 'B2-2: an option row has other fields: '.json_encode($keys));
    }
});

it('B2-2: only ACTIVE employees, even when searched by the terminated employee\'s exact number or name', function () {
    foreach ([[], ['search' => (string) $this->gone->employee_number], ['search' => (string) $this->gone->full_name_en]] as $query) {
        $r = b2Options($this->w->hr, $query);
        expect($r->status())->toBe(200, 'B2-2: GET employees/options answered '.$r->status())
            ->and(in_array($this->gone->id, b2Ids($r), true))->toBeFalse('B2-2: a terminated employee is offered ('.json_encode($query).')');
    }
    expect(b2Ids(b2Options($this->w->hr)))->toContain($this->w->colleague->employee_id); // guard: active ones are listed
});

it('B2-2 (scope): HR, the CEO, the Deputy and every head pick any active employee; team=1 narrows a head to its subtree; nobody else picks (403)', function () {
    $everyone = Employee::query()->where('status', EmployeeStatus::Active)->pluck('id')->all();
    foreach (['hr', 'ceo', 'deputy', 'itManager', 'gmManager'] as $who) {
        $r = b2Options($this->w->{$who});
        expect($r->status())->toBe(200, "B2-2: {$who} got ".$r->status());
        $ids = b2Ids($r);
        $others = array_values(array_diff($everyone, [$this->w->{$who}->employee_id])); // listing oneself is optional
        expect(array_values(array_diff($others, $ids)))->toBe([], "B2-2: {$who} misses active employees")
            ->and(array_values(array_diff($ids, $everyone)))->toBe([], "B2-2: {$who} is offered someone who is not an active employee");
    }

    $team = b2Options($this->w->itManager, ['team' => 1]);
    expect($team->status())->toBe(200, 'B2-2: team=1 answered '.$team->status());
    $it = Employee::query()->where('department_id', $this->w->it->id)->where('status', EmployeeStatus::Active)->pluck('id')->all();
    expect(array_values(array_diff(b2Ids($team), $it)))->toBe([], 'B2-2: team=1 offers the IT head employees outside its subtree')
        ->and(b2Ids($team))->toContain($this->w->employee->employee_id);

    $storekeeper = CoreWorld::user($this->w->ops, ['storekeeper']);
    foreach (['employee' => $this->w->employee, 'opsWorker' => $this->w->opsWorker, 'storekeeper' => $storekeeper, 'sysadmin' => $this->w->sysadmin] as $who => $viewer) {
        expect(b2Options($viewer)->status())->toBe(403, "B2-2: {$who} may not use the picker");
    }
});

it('B2-2: search matches the name or number only; an email, phone or national id finds nothing (no oracle)', function () {
    $colleague = $this->w->colleague->employee->fresh();
    expect(in_array($colleague->id, b2Ids(b2Options($this->w->hr, ['search' => (string) $colleague->employee_number])), true))->toBeTrue('B2-2: search by number does not work');
    foreach (['email' => (string) $colleague->email, 'phone' => '07701234567', 'national id' => 'NID-B2-SECRET'] as $what => $needle) {
        $r = b2Options($this->w->hr, ['search' => $needle]);
        expect($r->status())->toBe(200)
            ->and(in_array($colleague->id, b2Ids($r), true))->toBeFalse("B2-2: search by {$what} finds the employee (an oracle on a field the picker never shows)");
    }
});

it('B2-2: the picker is throttled (120 rapid calls reach a 429)', function () {
    $statuses = [];
    for ($i = 0; $i < 120; $i++) {
        $statuses[] = b2Options($this->w->hr, ['search' => 'a'.$i])->status();
    }
    expect(in_array(404, $statuses, true))->toBeFalse('B2-2: no route')
        ->and(in_array(429, $statuses, true))->toBeTrue('B2-2: 120 calls in a minute were never throttled');
});
