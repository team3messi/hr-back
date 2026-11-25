<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (the decisions item 5 bullets 2–3, the API contract (docs/DECISIONS.md); owner rule: complaint data never leaves
 * the complaint module).
 * (2) Scenario: a department head (or an employee) passes a filter naming a record outside their scope
 * (employee_id / department_id of another department). SAFE: 403 or an export with no data rows, never extra rows
 * (and never a name of the outside employee in the file).
 * (3) Scenario: a complaint list is exported. SAFE: there is no complaint list key (`complaints` → 422 unknown, every
 * role); `report_complaint_counts` → only the Deputy CEO (others 403), numbers only (no names / ids), equal to
 * GET complaints/stats/monthly for the same month (which already excludes what the Deputy may not count).
 * Contract note: report_complaint_counts takes filters {year, month} (the stats endpoint's own request rules).
 * FAILS today: POST /api/v1/exports does not exist (404).
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Modules\Complaints\Enums\ComplaintLevel;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

require_once __DIR__.'/ExportsSupport.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->x = expWorld();
});

/** 403, or a done export with no data row and without the outside employee's name. */
function expScopeAssertNoExtraRows(string $viewer, string $list, array $filters, string $outsideName): void
{
    $u = expViewer(test()->x, $viewer);
    $r = expPost($u, $list, $filters);
    expect($r->status())->toBeLessThan(500);
    if (in_array($r->status(), [403, 404], true)) { // A.18 (2026-11-25): an employee outside the scope answers 404
        return;
    }
    expect($r->status())->toBe(202, "EXP scope {$viewer}/{$list}: expected 403 or an empty export, got {$r->status()}: ".$r->getContent());
    $file = expDownload($u, (string) $r->json('data.id'));
    expect(expDataRows($file))->toBe([], "EXP scope {$viewer}/{$list}: rows outside the viewer's scope were exported")
        ->and(str_contains(expAllText($file), $outsideName))->toBeFalse();
}

it('EXP: (2) a filter outside the scope never adds rows', function (string $viewer, string $list, Closure $filters) {
    $w = $this->x->w;
    expScopeAssertNoExtraRows($viewer, $list, $filters($w), $w->opsWorker->employee->full_name_ar);
})->with([
    'DH leave_requests employee_id=OPS' => ['dept_head', 'leave_requests', fn ($w) => ['employee_id' => $w->opsWorker->employee_id]],
    'DH leave_requests department_id=OPS' => ['dept_head', 'leave_requests', fn ($w) => ['department_id' => $w->ops->id]],
    'DH employees department_id=OPS' => ['dept_head', 'employees', fn ($w) => ['department_id' => $w->ops->id]],
    'DH attendance_daily department_id=OPS' => ['dept_head', 'attendance_daily', fn ($w) => ['department_id' => $w->ops->id, 'date' => '2026-11-19']],
    'DH attendance_monthly department_id=OPS' => ['dept_head', 'attendance_monthly', fn ($w) => ['department_id' => $w->ops->id, 'year' => 2026, 'month' => 11]],
    'DH leave_balances department_id=OPS' => ['dept_head', 'leave_balances', fn ($w) => ['department_id' => $w->ops->id]],
    'DH custody_employee employee_id=OPS' => ['dept_head', 'custody_employee', fn ($w) => ['employee_id' => $w->opsWorker->employee_id]],
    'DH custody_department department_id=OPS' => ['dept_head', 'custody_department', fn ($w) => ['department_id' => $w->ops->id]],
    'DH item_requests employee_id=OPS' => ['dept_head', 'item_requests', fn ($w) => ['employee_id' => $w->opsWorker->employee_id]],
    'DH contracts employee_id=OPS' => ['dept_head', 'contracts', fn ($w) => ['employee_id' => $w->opsWorker->employee_id]],
    'DH evaluation_summaries employee_id=OPS' => ['dept_head', 'evaluation_summaries', fn ($w) => ['employee_id' => $w->opsWorker->employee_id, 'year' => 2026]],
    'employee leave_requests employee_id=OPS' => ['employee', 'leave_requests', fn ($w) => ['employee_id' => $w->opsWorker->employee_id]],
    'employee contracts employee_id=OPS' => ['employee', 'contracts', fn ($w) => ['employee_id' => $w->opsWorker->employee_id]],
    'employee attendance_daily employee_id=OPS' => ['employee', 'attendance_daily', fn ($w) => ['employee_id' => $w->opsWorker->employee_id, 'from' => '2026-11-17', 'to' => '2026-11-20']],
]);

it('EXP: (2) an export never accepts a filter its list doesn\'t have (422), and an in-scope filter keeps the scope', function () {
    // The security review's decision (reported by the developer): exports validate filters with the list's own rules and REFUSE unknown
    // keys (422), so a filter can never be silently dropped or added.
    $w = $this->x->w;
    $dh = expViewer($this->x, 'dept_head');
    expPost($dh, 'leave_requests', ['not_a_list_filter' => 'x'])->assertUnprocessable(); // a key GET leave-requests doesn't declare

    $api = expApi($dh, 'leave-requests', ['status' => 'approved']);
    $text = expAllText(expDownload($dh, expRun($dh, 'leave_requests', ['status' => 'approved'])));
    foreach (['employee', 'colleague', 'opsWorker'] as $who) {
        foreach ([(string) $w->{$who}->employee->full_name_ar, (string) $w->{$who}->employee->full_name_en] as $name) { // the list shows the request-language name
            if ($name !== '') {
                expect(str_contains($text, $name))->toBe(str_contains($api['body'], $name), "EXP: the head's filtered export vs the list for {$who}");
            }
        }
    }
    expect(str_contains($text, (string) $w->opsWorker->employee->full_name_ar) || str_contains($text, (string) $w->opsWorker->employee->full_name_en))->toBeFalse();
});

it('EXP: (3) there is no complaint list key: `complaints` → 422 (`list`) for every account type', function (string $viewer) {
    expPost(expViewer($this->x, $viewer), 'complaints', [])->assertUnprocessable()->assertJsonValidationErrors(['list']);
})->with(EXP_VIEWERS);

it('EXP: (3) report_complaint_counts → 403 for everyone but the Deputy CEO', function (string $viewer) {
    expect(expPost(expViewer($this->x, $viewer), 'report_complaint_counts', ['year' => 2026, 'month' => 11])->status())->toBe(403);
})->with(['employee', 'dept_head', 'hr', 'ceo', 'storekeeper', 'sysadmin']);

it('EXP: (3) the Deputy\'s complaint counts export: numbers only, equal to GET complaints/stats/monthly', function () {
    $w = $this->x->w;
    for ($i = 0; $i < 3; $i++) {
        CoreWorld::file($w->employee, [$w->colleague], ComplaintLevel::Confidential);
    }
    CoreWorld::file($w->opsWorker, [$w->deputy], ComplaintLevel::Confidential); // the Deputy is a party
    CoreWorld::file($w->colleague, [$w->opsWorker], ComplaintLevel::Normal);

    $deputy = expViewer($this->x, 'deputy');
    Sanctum::actingAs($deputy);
    $stats = $this->getJson('/api/v1/complaints/stats/monthly?year=2026&month=11')->assertOk()->json('data');

    $file = expDownload($deputy, expRun($deputy, 'report_complaint_counts', ['year' => 2026, 'month' => 11]));
    $cells = [];
    foreach (expDataRows($file) as $texts) {
        $cells = [...$cells, ...array_values($texts)];
    }
    foreach ($stats as $metric => $value) {
        $shown = is_array($value) ? (string) ($value['display'] ?? $value['count'] ?? '') : (string) $value;
        if ($shown === '' || ! is_array($value)) {
            continue;
        }
        expect(in_array($shown, $cells, true) || in_array((string) ($value['count'] ?? ''), $cells, true))
            ->toBeTrue("EXP: the export's {$metric} count differs from the stats screen ({$shown})");
    }

    $text = expAllText($file);
    foreach ([$w->employee, $w->colleague, $w->opsWorker, $w->deputy, $w->itManager, $w->hr, $w->ceo] as $u) {
        expect(str_contains($text, $u->employee->full_name_ar))->toBeFalse('EXP: a person\'s name in the complaint counts export')
            ->and(str_contains($text, $u->employee->employee_number))->toBeFalse();
    }
    foreach (expCells($file) as $row) {
        foreach ($row as $cell) {
            expect(Str::isUuid(expNorm($cell->getValue())))->toBeFalse('EXP: an id in the complaint counts export');
        }
    }
    expect(str_contains($text, 'Subject text'))->toBeFalse()->and(str_contains($text, 'Description text'))->toBeFalse();
});
