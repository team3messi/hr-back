<?php

declare(strict_types=1);

/*
 * BYPASS PROBE. Target: tests/Security/Exports/. the API contract (docs/DECISIONS.md); export decision item 4 "filters widening the scope".
 * Code: src/Modules/Exports/Services/ReportSource.php:72-81 (source) and :127-144 (attendanceDepartments) pass the
 * report's department_id / employee_id straight to the source list; RequestExport.php:128 only checks the keys.
 * Scenario: the IT head runs every department-filtered report with department_id = OPS (outside the subtree), and the
 * custody report with employee_id of an OPS worker; the employee (no team) runs the team reports.
 * SAFE: 403 (or 422), or a done file that carries no OPS name and only zero counts.
 * Also (unknowns): report_* keys that are not in reportFilters (e.g. `scope`, `status`) → 422, never forwarded.
 */

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/ExportsSupport.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->x = expWorld();
});

function rbRun(Authenticatable $user, string $key, array $filters): ?string
{
    test()->travel(11)->minutes();
    $r = expPost($user, $key, $filters);
    expect($r->status())->toBeLessThan(500, "{$key}: 5xx");
    if (in_array($r->status(), [403, 422], true)) {
        return null;
    }
    expect($r->status())->toBe(202, "{$key}: ".$r->getContent());
    $id = (string) $r->json('data.id');
    $status = DB::table('exports')->where('id', $id)->value('status');
    if ($status !== 'done') {
        return null; // failed (forbidden) is safe
    }

    return expDownload($user, $id);
}

it('BYPASS reports: a head\'s department_id / employee_id outside the subtree never yields rows or counts', function () {
    $head = expViewer($this->x, 'dept_head');
    $ops = $this->x->w->ops->id;
    $opsName = (string) $this->x->w->opsWorker->employee->full_name_ar;
    $cases = [
        'report_headcount' => ['department_id' => $ops],
        'report_attendance_monthly' => ['department_id' => $ops, 'year' => 2026, 'month' => 11],
        'report_lateness' => ['department_id' => $ops, 'year' => 2026, 'month' => 11],
        'report_leave_balances' => ['department_id' => $ops, 'at' => '2026-11-22'],
        'report_custody' => ['employee_id' => $this->x->w->opsWorker->employee_id],
    ];
    foreach ($cases as $key => $filters) {
        $path = rbRun($head, $key, $filters);
        if ($path === null) {
            continue;
        }
        $text = expAllText($path);
        expect($text)->not->toContain($opsName, "BYPASS {$key}: an OPS employee in the head's report");
        foreach (expDataRows($path) as $row) {
            foreach ($row as $cell) {
                if (is_numeric($cell)) {
                    expect((float) $cell)->toBe(0.0, "BYPASS {$key}: a non-zero count/value for a department outside the head's subtree");
                }
            }
        }
    }
});

it('BYPASS reports: a key the report does not take (scope / status / per-source keys) → 422, never forwarded', function () {
    $hr = expViewer($this->x, 'hr');
    foreach ([
        ['report_requests', ['scope' => 'mine']],
        ['report_headcount', ['status' => 'terminated']],
        ['report_custody', ['status' => 'returned']],
        ['report_contracts_ending', ['ends_before' => '2030-01-01']],
        ['report_complaint_counts', ['department_id' => $this->x->w->it->id, 'year' => 2026, 'month' => 11]],
    ] as [$key, $filters]) {
        $this->travel(11)->minutes();
        expect(expPost($hr, $key, $filters)->status())->toBe(422, "BYPASS {$key}: an extra filter was accepted");
    }
});
