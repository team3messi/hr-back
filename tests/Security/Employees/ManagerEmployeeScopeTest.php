<?php

declare(strict_types=1);

/*
 * SECURITY CHECK (urgent, owner, 2026-11-25): "a department manager gets ALL employees from GET employees".
 * Rules: a department manager (role employee) sees the departments they head INCLUDING sub-departments, plus
 * themselves, never salary / financial fields; HR, the CEO and the Deputy see everyone (employees.view_all); a plain
 * employee sees only themselves. Outside the scope: 404 (A.18). Scope before filters: a filter pointing outside the scope
 * gives an empty list, never extra rows. Decided exception (B2-2 / B3-4): GET employees/options is a picker of ALL
 * active employees as {id, employee_number, name} for HR, the CEO, the Deputy and every head (`team=1` narrows).
 * World: CoreWorld (gm ⊃ it; hrd; ops). The manager under test is the GM head (role employee): scope = GM + IT + self.
 * Outsider: an OPS employee.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-25 10:00:00');
    $this->w = CoreWorld::build();
    // More people on both sides of the boundary (enough for more than one page at per_page=5).
    foreach (range(1, 4) as $i) {
        Employee::factory()->inDepartment($this->w->it)->create();
        Employee::factory()->inDepartment($this->w->ops)->create();
        Employee::factory()->inDepartment($this->w->hrd)->create();
    }
    $this->manager = $this->w->gmManager->fresh();
    $this->scope = Employee::query()->whereIn('department_id', [$this->w->gm->id, $this->w->it->id])->pluck('id')->push($this->manager->employee_id)->unique()->values()->all();
    $this->outsider = $this->w->opsWorker->fresh()->employee;
    $this->insider = $this->w->employee->fresh()->employee; // in IT (a sub-department of GM)
});

function mesGet(User $u, string $uri): TestResponse
{
    app('auth')->forgetGuards();
    Sanctum::actingAs($u->fresh());

    return test()->getJson($uri);
}

/** @return list<string> every employee id on every page of a paginated list (page or cursor) */
function mesAllIds(User $u, string $uri): array
{
    $ids = [];
    $next = $uri;
    for ($guard = 0; $guard < 50 && $next !== null; $guard++) {
        $r = mesGet($u, $next);
        if ($r->status() !== 200) {
            return ['__status_'.$r->status()];
        }
        foreach ((array) $r->json('data') as $row) {
            $ids[] = (string) ($row['id'] ?? '');
        }
        $cursor = $r->json('meta.next_cursor');
        $page = $r->json('meta.current_page');
        $last = $r->json('meta.last_page');
        $sep = str_contains($uri, '?') ? '&' : '?';
        $next = is_string($cursor) && $cursor !== '' ? $uri.$sep.'cursor='.urlencode($cursor)
            : (is_int($page) && is_int($last) && $page < $last ? $uri.$sep.'page='.($page + 1) : null);
    }

    return $ids;
}

it('MANAGER SCOPE (HIGH): GET employees for a department head never returns anyone outside their subtree + self, with any filter or page', function () {
    $outsiderName = (string) $this->outsider->full_name_ar;
    $calls = [
        'plain' => '/api/v1/employees',
        'per_page=5 (pages)' => '/api/v1/employees?per_page=5',
        'per_page=100' => '/api/v1/employees?per_page=100',
        'department_id=OPS' => '/api/v1/employees?department_id='.$this->w->ops->id,
        'department_id=HRD' => '/api/v1/employees?department_id='.$this->w->hrd->id,
        'q=outsider name' => '/api/v1/employees?q='.urlencode($outsiderName),
        'search=outsider name' => '/api/v1/employees?search='.urlencode($outsiderName),
        'q=outsider number' => '/api/v1/employees?q='.urlencode((string) $this->outsider->employee_number),
        'status=terminated' => '/api/v1/employees?status=terminated',
        'status=active' => '/api/v1/employees?status=active',
        'include_inactive=1' => '/api/v1/employees?include_inactive=1',
        'scope=all' => '/api/v1/employees?scope=all',
    ];
    $leaks = [];
    $table = [];
    foreach ($calls as $label => $uri) {
        $ids = mesAllIds($this->manager, $uri);
        $outside = array_values(array_diff(array_filter($ids, fn ($id) => ! str_starts_with($id, '__status_')), $this->scope));
        $table[] = sprintf('%-22s manager → %s', $label, str_starts_with($ids[0] ?? '', '__status_') ? substr($ids[0], 9) : count($ids).' rows, '.count($outside).' outside scope');
        if ($outside !== []) {
            $leaks[] = "{$label}: ".count($outside).' employee(s) outside the subtree';
        }
    }
    $full = mesAllIds($this->manager, '/api/v1/employees?per_page=100');
    fwrite(STDERR, "\nMANAGER SCOPE, GET employees (scope = ".count($this->scope)." people):\n".implode("\n", $table)."\n");
    expect($leaks)->toBe([], "MANAGER SCOPE LEAK:\n".implode("\n", $leaks))
        ->and(array_values(array_diff($this->scope, $full)))->toBe([], 'MANAGER SCOPE: the head does not see their whole subtree + self');
    // No financial field for a head.
    $rows = (array) mesGet($this->manager, '/api/v1/employees?per_page=100')->json('data');
    // The head's OWN row may carry their own salary (F6: the employee themself); nobody else's.
    $others = collect($rows)->filter(fn (array $r) => ($r['id'] ?? null) !== $this->manager->employee_id
        && (array_key_exists('current_salary', $r) || array_key_exists('salary', $r)))->pluck('id')->all();
    fwrite(STDERR, 'salary keys on rows: own row '.(collect($rows)->contains(fn (array $r) => ($r['id'] ?? null) === $this->manager->employee_id && array_key_exists('current_salary', $r)) ? 'yes' : 'no').', others '.count($others)."\n");
    expect($others)->toBe([], 'MANAGER SCOPE LEAK: a salary field on another employee\'s row');
});

it('MANAGER SCOPE: HR, the CEO and the Deputy see everyone; a plain employee sees only themselves (or 403)', function () {
    $everyone = Employee::query()->pluck('id')->all();
    $table = [];
    foreach (['hr' => $this->w->hr, 'ceo' => $this->w->ceo, 'deputy' => $this->w->deputy] as $label => $u) {
        $ids = mesAllIds($u, '/api/v1/employees?per_page=100');
        $table[] = "{$label}: ".count($ids).' of '.count($everyone);
        expect(array_values(array_diff($everyone, $ids)))->toBe([], "MANAGER SCOPE: {$label} does not see everyone");
    }
    $plain = $this->w->colleague;
    $ids = mesAllIds($plain, '/api/v1/employees?per_page=100');
    $table[] = 'plain employee: '.(str_starts_with($ids[0] ?? '', '__status_') ? substr($ids[0], 9) : count($ids).' rows');
    fwrite(STDERR, "\nMANAGER SCOPE, other roles:\n".implode("\n", $table)."\n");
    expect(str_starts_with($ids[0] ?? '', '__status_403') || $ids === [(string) $plain->employee_id] || $ids === [])->toBeTrue('MANAGER SCOPE LEAK: a plain employee lists others: '.count($ids).' rows');
});

it('MANAGER SCOPE (HIGH, A.18): a head never reads an employee OUTSIDE the subtree, or any of their sub-resources (404)', function () {
    $o = $this->outsider->id;
    $in = $this->insider->id;
    $subs = ['', '/overview', '/attendance', '/attendance/monthly?month=2026-11', '/attendance/punches', '/leave-balances', '/leave-balances/history',
        '/leave-entitlements', '/leave-types/available', '/contracts', '/custody', '/documents', '/request-history', '/job-history', '/photo',
        '/evaluations/summary', '/schedule', '/clearance', '/termination-checks'];
    $leaks = [];
    $table = [];
    foreach ($subs as $sub) {
        $out = mesGet($this->manager, "/api/v1/employees/{$o}{$sub}")->status();
        $inside = mesGet($this->manager, "/api/v1/employees/{$in}{$sub}")->status();
        $hr = mesGet($this->w->hr, "/api/v1/employees/{$o}{$sub}")->status();
        $table[] = sprintf('%-28s outsider → %d | insider → %d | HR on outsider → %d', 'employees/{id}'.($sub === '' ? '' : $sub), $out, $inside, $hr);
        if ($out !== 404) { // A.18: an employee outside the viewer's scope answers 404, like an unknown id
            $leaks[] = "employees/{id}{$sub}: {$out} for an outsider (expected 404)";
        }
    }
    $photo = mesGet($this->manager, "/api/v1/files/employee-photos/{$o}")->status();
    $table[] = "files/employee-photos/{id}     outsider → {$photo}";
    if ($photo !== 404) { // A.18
        $leaks[] = "files/employee-photos: {$photo} for an outsider (expected 404)";
    }
    fwrite(STDERR, "\nMANAGER SCOPE, single employee (manager):\n".implode("\n", $table)."\n");
    expect($leaks)->toBe([], "MANAGER SCOPE LEAK:\n".implode("\n", $leaks));
});

it('MANAGER SCOPE: pickers: employees/options is the decided B2-2 picker (all active, minimal fields); team=1 stays in the subtree; others scoped', function () {
    $table = [];
    $all = mesAllIds($this->manager, '/api/v1/employees/options?per_page=100');
    $team = mesAllIds($this->manager, '/api/v1/employees/options?team=1&per_page=100');
    $rows = (array) mesGet($this->manager, '/api/v1/employees/options?per_page=100')->json('data');
    $keys = collect($rows)->flatMap(fn (array $r) => array_keys($r))->unique()->sort()->values()->all();
    $table[] = 'employees/options (manager): '.count($all).' rows, keys '.json_encode($keys);
    $table[] = 'employees/options?team=1 (manager): '.count($team).' rows, '.count(array_diff($team, $this->scope)).' outside';
    expect(array_values(array_diff($keys, ['id', 'employee_number', 'name'])))->toBe([], 'MANAGER SCOPE LEAK: the picker carries more than {id, employee_number, name}')
        ->and(array_values(array_diff($team, $this->scope)))->toBe([], 'MANAGER SCOPE LEAK: team=1 goes outside the subtree');
    $plain = mesGet($this->w->colleague, '/api/v1/employees/options')->status();
    $table[] = "employees/options (plain employee): {$plain}";
    expect($plain)->toBe(403, 'MANAGER SCOPE: a plain employee reaches the employee picker');
    foreach (['complaints/accused-options', 'store/recipients', 'users', 'delegations', 'complaint-delegations'] as $uri) {
        $r = mesGet($this->manager, "/api/v1/{$uri}");
        $table[] = sprintf('%-28s manager → %d (%d rows)', $uri, $r->status(), count((array) $r->json('data')));
    }
    $users = mesGet($this->manager, '/api/v1/users')->status();
    expect($users)->toBe(403, 'MANAGER SCOPE LEAK: a head lists user accounts');
    fwrite(STDERR, "\nMANAGER SCOPE, pickers:\n".implode("\n", $table)."\n");
});

it('MANAGER SCOPE (HIGH): JSON exports with filters pointing outside the subtree return no outsider', function () {
    $o = $this->outsider;
    $cases = [
        'employees, department_id=OPS' => ['employees', ['department_id' => $this->w->ops->id]],
        'employees, no filter' => ['employees', []],
        'attendance_daily, employee_id=outsider' => ['attendance_daily', ['employee_id' => $o->id]],
        'attendance_monthly, employee_id=outsider' => ['attendance_monthly', ['employee_id' => $o->id, 'month' => '2026-11']],
        'leave_balances, employee_id=outsider' => ['leave_balances', ['employee_id' => $o->id]],
        'contracts, employee_id=outsider' => ['contracts', ['employee_id' => $o->id]],
        'custody_employee, employee_id=outsider' => ['custody_employee', ['employee_id' => $o->id]],
    ];
    $leaks = [];
    $table = [];
    foreach ($cases as $label => [$list, $filters]) {
        app('auth')->forgetGuards();
        Sanctum::actingAs($this->manager->fresh());
        $r = test()->postJson('/api/v1/exports', ['list' => $list, 'format' => 'json', 'filters' => (object) $filters]);
        $body = (string) $r->getContent();
        $hit = str_contains($body, (string) $o->full_name_ar) || str_contains($body, (string) $o->employee_number);
        $outsiders = Employee::query()->whereNotIn('id', $this->scope)->get(['full_name_ar', 'employee_number']);
        $any = $outsiders->contains(fn ($e) => str_contains($body, (string) $e->employee_number) || str_contains($body, (string) $e->full_name_ar));
        $table[] = sprintf('%-40s → %d%s', $label, $r->status(), $r->status() === 200 ? ' ('.count((array) $r->json('data')).' rows'.($any ? ', OUTSIDERS PRESENT' : '').')' : '');
        if ($r->status() === 200 && ($hit || $any)) {
            $leaks[] = "{$label}: outsiders in the rows";
        }
    }
    fwrite(STDERR, "\nMANAGER SCOPE, JSON exports (manager):\n".implode("\n", $table)."\n");
    expect($leaks)->toBe([], "MANAGER SCOPE LEAK:\n".implode("\n", $leaks));
});
