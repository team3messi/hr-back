<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (Phase 11 group 2, §4 Employment type; owner Q-E1, lead pin E1, 2026-11-22). Target: tests/Security/Employees/.
 * `employment_type` (permanent | fixed_term | part_time | trainee) is a FILTER on GET employees, attendance/department,
 * attendance/monthly, leave-requests, leave-balances, contracts, the employee-grouped reports and the exports of each.
 * SAFE: the filter never widens a list's scope: the same status as without it, never a row outside the viewer's
 * scope (a trainee outside the head's subtree never appears), the in-scope trainee still appears; an invalid value → 422.
 */

use Illuminate\Support\Facades\DB;

require_once dirname(__DIR__).'/Exports/ExportsSupport.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->x = expWorld();
    $this->w = $this->x->w;
    $this->inside = $this->w->employee->employee; // IT: in the IT head's subtree
    $this->outside = $this->w->opsWorker->employee; // OPS: outside it
    foreach ([$this->inside, $this->outside] as $e) {
        $e->forceFill(['employment_type' => 'trainee'])->save();
    }
    $this->head = $this->w->itManager->fresh();
});

/** @return array<string, array{0: string, 1: array<string, mixed>}> list label → [path, base query] */
function etLists(stdClass $x): array
{
    return [
        'employees' => ['employees', []],
        'attendance/department' => ['attendance/department', ['department_id' => $x->w->it->id, 'date' => '2026-11-19']],
        'attendance/monthly' => ['attendance/monthly', ['department_id' => $x->w->it->id, 'year' => 2026, 'month' => 11]],
        'leave-requests' => ['leave-requests', []],
        'leave-balances' => ['leave-balances', []],
        'contracts' => ['contracts', []],
    ];
}

it('EMPTYPE: the employment_type filter never widens a list for a department head', function () {
    foreach (etLists($this->x) as $label => [$path, $query]) {
        $plain = expApi($this->head, $path, $query);
        $filtered = expApi($this->head, $path, [...$query, 'employment_type' => 'trainee']);
        expect($filtered['status'])->toBe($plain['status'], "EMPTYPE: {$label} answers {$filtered['status']} with the filter, {$plain['status']} without");
        if ($plain['status'] !== 200) {
            continue;
        }
        expect(str_contains($filtered['body'], $this->outside->id))->toBeFalse("EMPTYPE: {$label} shows a trainee outside the head's subtree");
        if (str_contains($plain['body'], $this->inside->id)) {
            expect(str_contains($filtered['body'], $this->inside->id))->toBeTrue("EMPTYPE: {$label} lost the in-scope trainee (the filter does nothing)");
        }
        $permanent = $this->w->colleague->employee_id; // IT, permanent: in scope, filtered out
        if (str_contains($plain['body'], $permanent)) {
            expect(str_contains($filtered['body'], $permanent))->toBeFalse("EMPTYPE: {$label} ignores the filter (a permanent employee is still listed)");
        }
        expect(count($filtered['rows']))->toBeLessThanOrEqual(count($plain['rows']), "EMPTYPE: {$label} has more rows with the filter");
    }
});

it('EMPTYPE: an invalid employment_type is refused (422) on every list that takes it', function () {
    $hr = $this->w->hr->fresh();
    foreach (etLists($this->x) as $label => [$path, $query]) {
        $r = expApi($hr, $path, [...$query, 'employment_type' => 'contractor']);
        expect($r['status'])->toBe(422, "EMPTYPE: {$label} answered {$r['status']} for an invalid employment_type");
    }
});

it('EMPTYPE: HR filters by trainee and gets exactly the trainees', function () {
    $r = expApi($this->w->hr->fresh(), 'employees', ['employment_type' => 'trainee']);
    expect($r['status'])->toBe(200);
    $ids = collect($r['rows'])->pluck('id')->sort()->values()->all();
    expect($ids)->toBe(collect([$this->inside->id, $this->outside->id])->sort()->values()->all());
});

it('EMPTYPE: the export and the headcount report with the filter stay in the head\'s scope', function () {
    $path = expDownload($this->head, expRun($this->head, 'employees', ['employment_type' => 'trainee']));
    $text = expAllText($path);
    expect($text)->not->toContain((string) $this->outside->full_name_ar)->not->toContain($this->outside->id);

    $this->travel(11)->minutes(); // the Q5 export rate limit
    $report = expDownload($this->head, expRun($this->head, 'report_headcount', ['department_id' => $this->w->it->id, 'employment_type' => 'trainee']));
    expect(expAllText($report))->not->toContain((string) $this->w->ops->name_ar);
});
