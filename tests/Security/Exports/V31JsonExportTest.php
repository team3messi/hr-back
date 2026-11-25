<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (decision V31, docs/DECISIONS.md; FULL tier, security review, 2026-11-24).
 * DECIDED (V31): list exports are built in the frontend from JSON: POST exports {format: "json"} returns every row
 * matching the filters directly (same columns and scope as the Excel export, no pagination) up to a configured limit
 * (default 10,000; above it 422: narrow the filters). Same mayExport check, scoping and audit entry (who, list,
 * filters, row count). Values are raw (the frontend escapes = + - @ TAB CR). Official documents stay on the queued path.
 * Pins:
 *  (1) authorization: for every list × viewer the JSON export answers 403 exactly where the xlsx export is refused
 *      (and 422 where it is 422); never 5xx;
 *  (2) scope / masking: where allowed (200), the JSON rows are the xlsx export's rows (same count, same values, in
 *      the same column order), i.e. never more rows or fields than the list; nothing the list hides is in the body;
 *  (3) no pagination: all rows matching the filters in one response (more than one list page);
 *  (4) limit: config('hr.exports.json_max_rows') (contract note: that key), default 10,000; above it → 422 asking to
 *      narrow the filters (`filters` error), with no row in the body; at the limit → 200;
 *  (5) audit: ALWAYS one export.requested row (actor, list, format json, filters, row_count), also for an empty
 *      result; none for a refused (403 / 422) request; no row value in the audit row;
 *  (6) raw values: a name starting with = + - @ TAB CR comes back unchanged (no leading quote) in JSON;
 *  (4b) owner amendment (2026-11-24): a JSON export refused for exceeding the limit COUNTS against the rate limit (the
 *      slot is not given back); still 422 on filters and nothing audited. Built and untagged 2026-11-24;
 *  (7) throttle like other exports: the 6th export (json or xlsx) within 10 minutes → 429;
 *  (8) backend-only exports stay off the JSON path (owner, 2026-11-24): store_workbook and room_inventory with format
 *      json → 422 (nothing returned, nothing audited); the queued xlsx list export stays alongside json (202).
 * Response contract note: 200 {data: [...rows]}; a row is a list of cell values, or an object whose values are the
 * cells in the xlsx column order. No queued export row, no file.
 * Tagged: fails today (format json is not accepted).
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;

require_once __DIR__.'/ExportsSupport.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->x = expWorld();
});

function v31Json(User $user, string $list, array $filters): TestResponse
{
    app('auth')->forgetGuards();
    Sanctum::actingAs($user);

    return test()->postJson('/api/v1/exports', ['list' => $list, 'format' => 'json', 'filters' => (object) $filters]);
}

/** @return list<list<string>> the JSON rows as normalized cell texts, in column order */
function v31Rows(TestResponse $r): array
{
    $data = $r->json('data');
    expect(is_array($data) && array_is_list($data))->toBeTrue('V31: data is not a list of rows: '.mb_substr((string) $r->getContent(), 0, 300));

    return array_map(fn ($row): array => array_map(fn ($v): string => is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : expNorm($v), array_values((array) $row)), $data);
}

/** @param list<list<string>> $rows */
function v31Sorted(array $rows): array
{
    $lines = array_map(fn (array $r): string => implode("\u{1F}", $r), $rows);
    sort($lines);

    return $lines;
}

it('V31 (1)(2): JSON export = xlsx export: same decision, same rows and values, never more', function (string $case, string $viewer) {
    [$key, $filtersFn] = expCases()[$case];
    $user = expViewer($this->x, $viewer);
    $filters = $filtersFn($this->x, $user);

    $xlsx = expPost($user, $key, $filters);
    $json = v31Json($user, $key, $filters);
    expect($json->status())->toBeLessThan(500, "V31 {$case}/{$viewer}: 5xx");

    if (in_array($xlsx->status(), [403, 404, 422], true)) { // 404: A.18, an employee outside the viewer's scope
        expect($json->status())->toBe($xlsx->status(), "V31 {$case}/{$viewer}: xlsx answers {$xlsx->status()}, json {$json->status()}");

        return;
    }
    expect($xlsx->status())->toBe(202, 'setup: xlsx export');
    expect($json->status())->toBe(200, "V31 {$case}/{$viewer}: xlsx allowed, json answered {$json->status()}: ".mb_substr((string) $json->getContent(), 0, 300));

    $file = expDownload($user, (string) $xlsx->json('data.id'));
    $fileRows = array_map(fn (array $r): array => array_values($r), expDataRows($file));
    $jsonRows = v31Rows($json);
    // Trailing empty cells are not written to xlsx: compare with the JSON rows trimmed the same way.
    $trim = fn (array $r): array => array_values(array_slice($r, 0, (int) (array_key_last(array_filter($r, fn (string $t): bool => $t !== '')) ?? -1) + 1));
    expect(count($jsonRows))->toBe(count($fileRows), "V31 {$case}/{$viewer}: row count differs from the xlsx export")
        ->and(v31Sorted(array_map($trim, $jsonRows)))->toBe(v31Sorted(array_map($trim, $fileRows)), "V31 {$case}/{$viewer}: the JSON values differ from the xlsx export");

    $body = (string) $json->getContent();
    $fileText = expAllText($file);
    foreach (expSensitiveNeedles($this->x) as $needle) {
        if (! str_contains($fileText, $needle)) {
            expect(str_contains(json_encode($json->json(), JSON_UNESCAPED_UNICODE) ?: $body, $needle))->toBeFalse("V31 {$case}/{$viewer}: the JSON reveals \"{$needle}\", which the export / list hides");
        }
    }
})->with(array_keys(expCases()))->with(EXP_VIEWERS);

it('V31 (3): no pagination: every matching row in one response', function () {
    Employee::factory()->count(120)->inDepartment($this->x->w->it)->create();
    $hr = expViewer($this->x, 'hr');
    $expected = Employee::query()->count();
    $r = v31Json($hr, 'employees', []);
    expect($r->status())->toBe(200)
        ->and(count(v31Rows($r)))->toBe($expected, 'V31 (3): the JSON export is paginated or capped below the limit')
        ->and($r->json('meta.next_cursor'))->toBeNull()
        ->and($r->json('links.next'))->toBeNull();
});

it('V31 (4): the limit comes from config (default 10,000); above it 422 asking to narrow the filters, nothing returned', function () {
    expect(config('hr.exports.json_max_rows'))->toBe(10000, 'V31 (4): config hr.exports.json_max_rows is not 10,000 by default');
    $hr = expViewer($this->x, 'hr');
    $count = Employee::query()->count();

    config(['hr.exports.json_max_rows' => $count]);
    expect(v31Json($hr, 'employees', [])->status())->toBe(200, 'V31 (4): exactly the limit is refused');

    config(['hr.exports.json_max_rows' => $count - 1]);
    $audits = DB::table('audit_logs')->where('action', 'export.requested')->count();
    $r = v31Json($hr, 'employees', []);
    expect($r->status())->toBe(422, 'V31 (4): above the limit answered '.$r->status())
        ->and($r->json('errors.filters'))->not->toBeNull('V31 (4): the 422 does not point at the filters')
        ->and($r->json('data'))->toBeNull('V31 (4): rows came back with the 422')
        ->and(str_contains((string) $r->getContent(), (string) $this->x->w->employee->employee->full_name_ar))->toBeFalse('V31 (4): a row value is in the 422 body');
    expect(DB::table('audit_logs')->where('action', 'export.requested')->count())->toBe($audits, 'V31 (4): a refused request was audited as a request');
    // A narrowing filter brings it under the limit again.
    expect(v31Json($hr, 'employees', ['department_id' => $this->x->w->it->id])->status())->toBe(200);
});

it('V31 (4b, owner amendment 2026-11-24): an over-limit JSON export counts against the rate limit (slot not given back)', function () {
    $hr = expViewer($this->x, 'hr');
    config(['hr.exports.json_max_rows' => max(1, Employee::query()->count() - 1)]);
    $audits = DB::table('audit_logs')->where('action', 'export.requested')->count();
    for ($i = 1; $i <= 5; $i++) {
        $r = v31Json($hr, 'employees', []);
        expect($r->status())->toBe(422, "V31 (4b): oversized request {$i} answered ".$r->status())
            ->and($r->json('errors.filters'))->not->toBeNull("V31 (4b): oversized request {$i} does not point at the filters");
    }
    expect(DB::table('audit_logs')->where('action', 'export.requested')->count())->toBe($audits, 'V31 (4b): an oversized request was audited');
    // The 6th export within 10 minutes, of any format, is throttled.
    expect(expPost($hr, 'employees', [])->status())->toBe(429, 'V31 (4b): after 5 oversized JSON requests an xlsx export is still accepted');
    expect(v31Json($hr, 'employees', ['department_id' => $this->x->w->it->id])->status())->toBe(429, 'V31 (4b): after 5 oversized JSON requests a JSON export is still accepted');
    // Another user is unaffected; the window still expires.
    expect(v31Json(expViewer($this->x, 'ceo'), 'employees', ['department_id' => $this->x->w->it->id])->status())->not->toBe(429);
    $this->travel(11)->minutes();
    expect(v31Json($hr, 'employees', ['department_id' => $this->x->w->it->id])->status())->toBe(200, 'V31 (4b): the window did not expire');
});

it('V31 (5): every JSON export is audited (actor, list, format json, filters, row_count), also an empty one; no row value', function () {
    $hr = expViewer($this->x, 'hr');
    $name = (string) $this->x->w->employee->employee->full_name_ar;
    foreach ([['department_id' => $this->x->w->it->id], ['search' => 'zz-no-match-'.bin2hex(random_bytes(3))]] as $filters) {
        $before = DB::table('audit_logs')->where('action', 'export.requested')->count();
        $r = v31Json($hr, 'employees', $filters);
        expect($r->status())->toBe(200);
        $rows = DB::table('audit_logs')->where('action', 'export.requested')->orderBy('id')->get();
        expect($rows->count())->toBe($before + 1, 'V31 (5): the JSON export is not audited exactly once');
        $row = $rows->last();
        $meta = json_decode((string) $row->meta, true);
        expect($row->actor_user_id)->toBe($hr->id)
            ->and($meta['list'] ?? null)->toBe('employees')
            ->and($meta['format'] ?? null)->toBe('json')
            ->and((array) ($meta['filters'] ?? []))->toBe($filters)
            ->and($meta['row_count'] ?? null)->toBe(count(v31Rows($r)))
            ->and(str_contains(json_encode($row, JSON_UNESCAPED_UNICODE), $name))->toBeFalse('V31 (5): a row value in the audit row');
    }
    // Refused: no export.requested.
    $before = DB::table('audit_logs')->where('action', 'export.requested')->count();
    expect(v31Json(expViewer($this->x, 'sysadmin'), 'employees', [])->status())->toBe(403);
    expect(DB::table('audit_logs')->where('action', 'export.requested')->count())->toBe($before);
});

it('V31 (6): values are raw: a formula-like name comes back unchanged (no leading quote)', function () {
    $hr = expViewer($this->x, 'hr');
    foreach (['=HYPERLINK("http://x","y")', '+1', '-1+1', '@SUM(A1)', "\t=1", "\r=1"] as $payload) {
        Employee::factory()->inDepartment($this->x->w->it)->create(['full_name_ar' => $payload, 'full_name_en' => $payload]);
    }
    $r = v31Json($hr, 'employees', []);
    expect($r->status())->toBe(200);
    $cells = collect($r->json('data'))->flatMap(fn ($row) => array_values((array) $row))->filter(fn ($v) => is_string($v))->all();
    foreach (['=HYPERLINK("http://x","y")', '+1', '-1+1', '@SUM(A1)', "\t=1", "\r=1"] as $payload) {
        expect(in_array($payload, $cells, true))->toBeTrue('V31 (6): the raw value '.json_encode($payload).' is missing or escaped')
            ->and(in_array("'".$payload, $cells, true))->toBeFalse('V31 (6): the value was escaped server-side');
    }
});

it('V31 (7): JSON exports share the export throttle: the 6th export in 10 minutes → 429; nothing returned', function () {
    $hr = expViewer($this->x, 'hr');
    for ($i = 0; $i < 3; $i++) {
        expect(v31Json($hr, 'employees', [])->status())->toBe(200);
    }
    expect(expPost($hr, 'employees', [])->status())->toBe(202);
    expect(expPost($hr, 'employees', [])->status())->toBe(202);
    $r = v31Json($hr, 'employees', []);
    expect($r->status())->toBe(429, 'V31 (7): the 6th export (json) in 10 minutes is accepted')
        ->and($r->json('data'))->toBeNull();
    expect(v31Json(expViewer($this->x, 'ceo'), 'employees', [])->status())->not->toBe(429, 'V31 (7): another user is throttled');
});

it('V31 (7): JSON exports are throttled on their own too (6 json in 10 minutes → 429)', function () {
    $hr = expViewer($this->x, 'hr');
    for ($i = 0; $i < 5; $i++) {
        expect(v31Json($hr, 'employees', [])->status())->toBe(200);
    }
    expect(v31Json($hr, 'employees', [])->status())->toBe(429);
    $this->travel(11)->minutes();
    expect(v31Json($hr, 'employees', [])->status())->toBe(200);
});

it('V31 (8): a JSON export never creates an export row or file; unknown list → 422; a bad format → 422', function () {
    $hr = expViewer($this->x, 'hr');
    $before = DB::table('exports')->count();
    expect(v31Json($hr, 'employees', [])->status())->toBe(200)
        ->and(DB::table('exports')->count())->toBe($before, 'V31 (8): the JSON export queued an export row');
    expect(v31Json($hr, 'no_such_list', [])->status())->toBe(422);
    Sanctum::actingAs($hr);
    expect($this->postJson('/api/v1/exports', ['list' => 'employees', 'format' => 'JSON ', 'filters' => (object) []])->status())->toBe(422);
});

it('V31 (8, owner): store_workbook and room_inventory stay backend-only: format json → 422, nothing returned or audited', function (string $list) {
    $before = DB::table('audit_logs')->where('action', 'export.requested')->count();
    foreach (['hr', 'storekeeper', 'ceo'] as $viewer) {
        $r = v31Json(expViewer($this->x, $viewer), $list, []);
        expect($r->status())->toBeIn([403, 422], "V31 (8) {$list}/{$viewer}: answered {$r->status()}")
            ->and($r->json('data'))->toBeNull();
    }
    $hr = expViewer($this->x, 'hr');
    expect(v31Json($hr, $list, [])->status())->toBe(422, "V31 (8) {$list}: format json is not refused with 422 for HR")
        ->and(DB::table('audit_logs')->where('action', 'export.requested')->count())->toBe($before);
})->with(['store_workbook', 'room_inventory']);

it('V31 (owner): the queued xlsx list export stays alongside json (202 queued)', function () {
    $hr = expViewer($this->x, 'hr');
    $r = expPost($hr, 'employees', []);
    expect($r->status())->toBe(202)
        ->and($r->json('data.status'))->toBe('queued');
});
