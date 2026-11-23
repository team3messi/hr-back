<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (ready-made reports; owner APPROVED all 8, 2026-11-22). A report is an existing list run
 * AS THE REQUESTER (same scope, masking and filters), optionally grouped into counts; who may run it = who may call its
 * source; nothing reads models directly. Checked here, per report × account type:
 * - who: allowed viewers get 202 → done; everyone else 403 (follows the source);
 * - rows / counts == the source list for that viewer (names come from the viewer's own GET employees (owner-approved
 * columns); sums of the
 * grouped counts == the source's row count); grouping never reveals rows the viewer can't list (no outside names,
 * departments or counts);
 * - report_contracts_ending has NO salary column (and no salary value) even for HR; report_requests for the CEO /
 * Deputy counts only their own requests (M-9); report_evaluation_completion is Deputy-only, no grades (H-07);
 * - restricted leave types stay masked for managers in report_leave_balances.
 * Contract note: report filters as in the API contract (docs/DECISIONS.md); the file is one sheet with a header row (M-15); a grouped report may add a
 * totals row (sums accept N or 2N for that reason).
 */

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Modules\Attendance\Models\AttendanceDay;

require_once __DIR__.'/ExportsSupport.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->x = expWorld();
});

/** @return array<string, list<string>> report key → viewers allowed by the API contract (docs/DECISIONS.md) */
function rptAllowed(): array
{
    return [
        'report_attendance_monthly' => ['dept_head', 'hr', 'ceo', 'deputy'],
        'report_lateness' => ['dept_head', 'hr', 'ceo', 'deputy'],
        'report_leave_balances' => ['dept_head', 'hr'],
        'report_contracts_ending' => ['hr'],
        'report_custody' => ['hr', 'storekeeper'],
        'report_headcount' => ['dept_head', 'hr', 'ceo', 'deputy'],
        'report_requests' => ['dept_head', 'hr', 'ceo', 'deputy'],
        'report_evaluation_completion' => ['deputy'],
    ];
}

function rptFilters(stdClass $x, string $key, string $viewer): array
{
    $dept = $viewer === 'dept_head' ? ['department_id' => $x->w->it->id] : [];

    return match ($key) {
        'report_attendance_monthly', 'report_lateness' => [...$dept, 'year' => 2026, 'month' => 11],
        'report_leave_balances' => [...$dept, 'at' => '2026-11-22'],
        'report_contracts_ending' => ['days' => 60],
        'report_custody' => [],
        'report_headcount' => $dept,
        'report_requests' => ['from' => '2026-11-01', 'to' => '2026-11-30'],
        'report_evaluation_completion' => ['year' => 2026, 'month' => 11],
    };
}

/** expRun after 11 minutes, so a test that runs several reports as one viewer stays under the Q5 rate limit. */
function rptRun(Authenticatable $user, string $list, array $filters): string
{
    test()->travel(11)->minutes();

    return expRun($user, $list, $filters);
}

/** Sum of every numeric cell in the data rows. */
function rptSum(string $path): float
{
    $sum = 0.0;
    foreach (expDataRows($path) as $row) {
        foreach ($row as $text) {
            if (is_numeric($text)) {
                $sum += (float) $text;
            }
        }
    }

    return $sum;
}

it('REP: who may run each report follows its source (others 403)', function () {
    foreach (rptAllowed() as $key => $allowed) {
        foreach (array_keys($this->x->viewers) as $viewer) {
            $this->travel(11)->minutes(); // stay under the owner's Q5 limit (5 exports per user per 10 minutes)
            $r = expPost(expViewer($this->x, $viewer), $key, rptFilters($this->x, $key, $viewer));
            if ($key === 'report_requests' && ! in_array($viewer, $allowed, true)) {
                // The feed's team scope is empty for an account with no team: 403, or a report that counts nothing.
                expect($r->status())->toBeIn([202, 403], "REP: report_requests as {$viewer} answered {$r->status()}");
                if ($r->status() === 202) { // counts == the viewer's own team feed (e.g. a storekeeper's item requests, store.view_all)
                    $feed = count(expApi(expViewer($this->x, $viewer), 'requests/feed', ['scope' => 'team', 'from' => '2026-11-01', 'to' => '2026-11-30'])['rows']);
                    $sum = (int) rptSum(expDownload(expViewer($this->x, $viewer), (string) $r->json('data.id')));
                    expect(in_array($sum, [$feed, 2 * $feed], true))->toBeTrue("REP: {$viewer}'s requests report counts {$sum}, its team feed has {$feed}");
                }

                continue;
            }
            $expected = in_array($viewer, $allowed, true) ? 202 : 403;
            expect($r->status())->toBe($expected, "REP: {$key} as {$viewer} answered {$r->status()} (expected {$expected})");
        }
    }
});

it('REP: attendance and lateness reports hold exactly the employees of the source list (subtree for a head)', function () {
    AttendanceDay::query()->where('employee_id', $this->x->w->colleague->employee_id)->whereDate('date', '2026-11-19')
        ->update(['first_in' => '2026-11-19 08:30:00', 'late_minutes' => 30]);

    foreach (['dept_head', 'hr'] as $viewer) {
        $user = expViewer($this->x, $viewer);
        $filters = rptFilters($this->x, 'report_attendance_monthly', $viewer);
        // Owner-approved columns: employee number + name, resolved through GET employees AS THE REQUESTER.
        $api = expApi($user, 'employees', $viewer === 'dept_head' ? ['department_id' => $this->x->w->it->id] : []);
        expect($api['status'])->toBe(200);
        $file = expAllText(expDownload($user, rptRun($user, 'report_attendance_monthly', $filters)));
        foreach (['employee', 'colleague', 'opsWorker'] as $who) {
            $name = (string) $this->x->w->{$who}->employee->full_name_ar;
            if (! str_contains($api['body'], $name)) {
                expect(str_contains($file, $name))->toBeFalse("REP: the attendance report names {$who}, absent from {$viewer}'s employees list");
            }
        }
        expect($file)->toContain((string) $this->x->w->colleague->employee->employee_number);

        $late = expAllText(expDownload($user, rptRun($user, 'report_lateness', $filters)));
        expect($late)->toContain((string) $this->x->w->colleague->employee->full_name_ar)
            ->not->toContain((string) $this->x->w->employee->employee->full_name_ar); // no lateness → not listed
    }
});

it('REP: the leave-balances report masks restricted types for a head and keeps the head\'s scope', function () {
    $head = expViewer($this->x, 'dept_head');
    $file = expAllText(expDownload($head, rptRun($head, 'report_leave_balances', rptFilters($this->x, 'report_leave_balances', 'dept_head'))));
    foreach ([$this->x->sick->id, $this->x->sick->name_ar, $this->x->sick->name_en, (string) $this->x->w->opsWorker->employee->full_name_ar] as $needle) {
        expect(str_contains($file, (string) $needle))->toBeFalse("REP: the head's leave-balances report reveals {$needle}");
    }
});

it('REP: the contracts-ending report has no salary column and no salary value, even for HR', function () {
    $hr = expViewer($this->x, 'hr');
    $path = expDownload($hr, rptRun($hr, 'report_contracts_ending', ['days' => 60]));
    $text = expAllText($path);
    foreach (array_values($this->x->salary) as $amount) {
        expect(str_contains($text, $amount))->toBeFalse('REP: a salary value is in the contracts-ending report');
    }
    expect(mb_strtolower(implode('|', array_map(fn ($c): string => expText($c), expCells($path)[0] ?? []))))->not->toContain('salary')->not->toContain('راتب');
    expect($text)->toContain((string) $this->x->w->employee->employee->full_name_ar); // ends 2026-12-31, within 60 days
});

it('REP: the headcount report counts only the viewer\'s scope (no outside department for a head)', function () {
    $head = expViewer($this->x, 'dept_head');
    $api = expApi($head, 'employees', ['department_id' => $this->x->w->it->id, 'status' => 'active']);
    $path = expDownload($head, rptRun($head, 'report_headcount', ['department_id' => $this->x->w->it->id]));
    $sum = rptSum($path);
    $n = count($api['rows']);
    expect(in_array((int) $sum, [$n, 2 * $n], true))->toBeTrue("REP: headcount sum {$sum} vs the head's list {$n}")
        ->and(expAllText($path))->not->toContain((string) $this->x->w->ops->name_ar);
});

it('REP: the requests report counts == the feed; the CEO and Deputy count only their own (M-9)', function () {
    $head = expViewer($this->x, 'dept_head');
    $feed = expApi($head, 'requests/feed', ['scope' => 'team', 'from' => '2026-11-01', 'to' => '2026-11-30']);
    $n = count($feed['rows']);
    $sum = rptSum(expDownload($head, rptRun($head, 'report_requests', rptFilters($this->x, 'report_requests', 'dept_head'))));
    expect(in_array((int) $sum, [$n, 2 * $n], true))->toBeTrue("REP: requests report sum {$sum} vs the head's feed {$n}");

    foreach (['ceo', 'deputy'] as $viewer) { // neither has own requests in this world
        $user = expViewer($this->x, $viewer);
        expect(rptSum(expDownload($user, rptRun($user, 'report_requests', rptFilters($this->x, 'report_requests', $viewer)))))
            ->toBe(0.0, "REP: {$viewer}'s requests report counts other people's requests");
    }
});

it('REP: the evaluation-completion report (Deputy only) carries no grades', function () {
    $deputy = expViewer($this->x, 'deputy');
    $path = expDownload($deputy, rptRun($deputy, 'report_evaluation_completion', ['year' => 2026, 'month' => 11]));
    $header = mb_strtolower(implode('|', array_map(fn ($c): string => expText($c), expCells($path)[0] ?? [])));
    expect($header)->not->toContain('grade')->not->toContain('distribution')->not->toContain('درجة');
});

it('REP: no report file ever carries a restricted type, a leave reason or a salary for a non-HR viewer', function () {
    foreach (rptAllowed() as $key => $allowed) {
        foreach (array_diff($allowed, ['hr']) as $viewer) {
            $user = expViewer($this->x, $viewer);
            $text = expAllText(expDownload($user, rptRun($user, $key, rptFilters($this->x, $key, $viewer))));
            foreach (expSensitiveNeedles($this->x) as $needle) {
                expect(str_contains($text, $needle))->toBeFalse("REP: {$key} as {$viewer} reveals {$needle}");
            }
        }
    }
});

it('REP (decision, 2026-11-22): the contracts-ending report has exactly the 5 approved columns', function () {
    // employee, department, employment type, contract end, renewal case status: nothing else is forwarded.
    $hr = expViewer($this->x, 'hr');
    $path = expDownload($hr, rptRun($hr, 'report_contracts_ending', ['days' => 60]));
    $header = array_values(array_filter(array_map(fn ($c): string => trim(expText($c)), expCells($path)[0] ?? []), fn (string $t): bool => $t !== ''));
    // "employee" may span its identity columns (id, number, names); anything else is a forwarded extra.
    $allowed = '/^(employee( id| number)?|full name( \\((arabic|english)\\))?|department|employment[ _]type|ends[ _]on|contract end.*|renewal[ _](case[ _])?status)$/i';
    foreach ($header as $h) {
        expect(preg_match($allowed, $h))->toBe(1, 'REP: contracts-ending forwards an extra column: '.$h.' ('.json_encode($header, JSON_UNESCAPED_UNICODE).')');
    }
});

it('REP (owner, M-9): a CEO heading a department counts that subtree in the requests report, == the team feed', function () {
    $this->x->w->ceo->removeRole('ceo'); // one CEO seat: the GM head takes it
    $ceo = $this->x->w->gmManager->fresh();
    $ceo->assignRole('ceo');
    $ceo = $ceo->fresh();
    $feed = expApi($ceo, 'requests/feed', ['scope' => 'team', 'from' => '2026-11-01', 'to' => '2026-11-30']);
    $n = count($feed['rows']);
    expect($n)->toBeGreaterThan(0, 'setup: the GM subtree has requests in November');
    $sum = rptSum(expDownload($ceo, rptRun($ceo, 'report_requests', ['from' => '2026-11-01', 'to' => '2026-11-30'])));
    expect(in_array((int) $sum, [$n, 2 * $n], true))->toBeTrue("REP: the heading CEO's requests report counts {$sum}, the team feed has {$n}");
});
