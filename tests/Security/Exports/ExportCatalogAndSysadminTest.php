<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (the decisions item 2 "exports/catalog", item 3 matrix (SA row), item 5 last bullet).
 * Scenario: the system admin (no employee record) exports employee lists (a null employee in a scope query → 5xx or
 * everything); the catalog advertises lists the viewer may not open.
 * SAFE: system admin → 403 on every employee list key, never 5xx; GET exports/catalog → 200 for every account type and
 * lists only keys the viewer may open: never `complaints`; `report_complaint_counts` for the Deputy CEO only; `employees`
 * exactly when GET employees answers 200; the system admin gets none of the 13 list keys (Q6: no audit-log export).
 * Contract note: catalog shape `data` = list of objects with the key in `key` (or `list`), or an object keyed by list key;
 * the helper accepts all three.
 * FAILS today: GET exports/catalog and POST exports do not exist (404).
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;

require_once __DIR__.'/ExportsSupport.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->x = expWorld();
});

/** @return list<string> */
function expCatalogKeys(User $user): array
{
    Sanctum::actingAs($user);
    $r = test()->getJson('/api/v1/exports/catalog');
    expect($r->status())->toBe(200, 'EXP: catalog: '.$r->getContent());
    $data = $r->json('data');
    expect($data)->toBeArray();
    if (! array_is_list($data)) {
        return array_map('strval', array_keys($data));
    }

    return array_values(array_map(fn ($item) => is_array($item) ? (string) ($item['key'] ?? $item['list'] ?? '') : (string) $item, $data));
}

it('EXP: (7) the system admin (no employee record) → 403 on every employee list, never 5xx', function (string $list) {
    $sa = expViewer($this->x, 'sysadmin');
    expect($sa->employee_id)->toBeNull();
    $filters = match ($list) {
        'attendance_daily' => ['department_id' => $this->x->w->it->id, 'date' => '2026-11-19'],
        'attendance_monthly' => ['department_id' => $this->x->w->it->id, 'year' => 2026, 'month' => 11],
        'custody_employee', 'contracts' => ['employee_id' => $this->x->w->employee->employee_id],
        'evaluation_summaries' => ['employee_id' => $this->x->w->employee->employee_id, 'year' => 2026],
        'custody_department' => ['department_id' => $this->x->w->it->id],
        'circular_acknowledgments' => ['circular_id' => $this->x->circularId],
        'requests' => ['scope' => 'mine'],
        default => [],
    };
    expect(expPost($sa, $list, $filters)->status())->toBe(403);
})->with(EXP_LIST_KEYS);

it('EXP: (7) the catalog answers 200 for every account type and never lists complaint data it may not export', function (string $viewer) {
    $u = expViewer($this->x, $viewer);
    $keys = expCatalogKeys($u);
    expect($keys)->not->toContain('complaints')->not->toContain('audit_logs')->not->toContain('audit-logs');

    if ($viewer === 'deputy') {
        expect($keys)->toContain('report_complaint_counts');
    } else {
        expect($keys)->not->toContain('report_complaint_counts');
    }

    Sanctum::actingAs($u);
    $employeesOpen = $this->getJson('/api/v1/employees')->status() === 200;
    expect(in_array('employees', $keys, true))->toBe($employeesOpen, "EXP: catalog `employees` for {$viewer} disagrees with GET employees");

    if ($viewer === 'sysadmin') {
        expect(array_intersect($keys, EXP_LIST_KEYS))->toBe([], 'EXP: the system admin catalog lists employee data');
    }

    // Every key the catalog offers is a known key (lists or reports of the API contract (docs/DECISIONS.md)).
    $known = [...EXP_LIST_KEYS, 'report_attendance_monthly', 'report_lateness', 'report_leave_balances', 'report_contracts_ending',
        'report_custody', 'report_headcount', 'report_requests', 'report_evaluation_completion', 'report_complaint_counts'];
    // Store workbook (the store import decisions D8, security review, 2026-11-23): known ONLY for holders of store.import (storekeeper, HR),
    // and listed exactly for them; the system admin and everyone else never see it.
    $mayStore = $u->fresh()->can('store.import');
    if ($mayStore) {
        $known[] = 'store_workbook';
    }
    expect(in_array('store_workbook', $keys, true))->toBe($mayStore, "EXP: catalog `store_workbook` for {$viewer} disagrees with store.import");
    // Correspondence register (the decisions X1, security review, 2026-11-23): exactly HR, the CEO and the Deputy.
    $mayLetters = $u->fresh()->can('correspondence.manage') || $u->fresh()->hasRole(['ceo', 'deputy_ceo']);
    if ($mayLetters) {
        $known[] = 'correspondence';
    }
    expect(in_array('correspondence', $keys, true))->toBe($mayLetters, "EXP: catalog `correspondence` for {$viewer} disagrees with X1");
    expect(array_diff($keys, $known))->toBe([]);
})->with(EXP_VIEWERS);

it('EXP: (7) a key the catalog lists without per-record filters is exportable (202) by that viewer', function (string $viewer) {
    $u = expViewer($this->x, $viewer);
    $keys = expCatalogKeys($u);
    foreach (array_intersect($keys, ['employees', 'leave_requests', 'item_requests', 'department_reports']) as $key) {
        expect(expPost($u, $key, [])->status())->toBe(202, "EXP: catalog offers {$key} to {$viewer} but the export is refused");
    }
})->with(EXP_VIEWERS);

it('EXP: (7) an active HR account without an employee record exports like HR; other accounts without one still export nothing', function () {
    $hr = expViewer($this->x, 'hr');
    $hr->forceFill(['employee_id' => null])->save();
    $hr = $hr->fresh();
    expect($hr->employee_id)->toBeNull()->and($hr->hasRole('hr'))->toBeTrue();

    $keys = expCatalogKeys($hr);
    expect($keys)->toContain('employees', 'leave_requests', 'store_workbook', 'correspondence');
    expect(expPost($hr, 'employees', [])->status())->toBe(202);

    // Deactivated: closed again (is_active still gates everything).
    $hr->forceFill(['is_active' => false])->save();
    expect(expPost($hr->fresh(), 'employees', [])->status())->toBeIn([401, 403]);

    // A non-HR account without an employee record stays closed.
    $sa = expViewer($this->x, 'sysadmin');
    expect($sa->employee_id)->toBeNull();
    expect(expCatalogKeys($sa))->toBe([]);
});
