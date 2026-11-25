<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (the decisions item 5 bullet 1 + the API contract (docs/DECISIONS.md); the decisions C5).
 * Scenario: an export builder that reads models directly would bypass the list's scope or H-17 / F6 masking, so an
 * export would hold rows or values the viewer cannot see on screen.
 * SAFE behaviour: for every list key × account type, the export is allowed exactly when the list API is (same filters);
 * the exported rows are the list's rows (same ids, same names / reasons); a value the list hides from this viewer
 * (restricted leave type, reason, salary) is never in the file; restricted leave reads "Leave"; salary only for HR and
 * on the viewer's own rows (C5). Known list the viewer may not open → 403; unknown key → 422 (`list`).
 * Mapping list key → list endpoint (and contract notes where the API contract (docs/DECISIONS.md) only names the key): see expCases in ExportsSupport.php.
 * Decision rule per case: list 200 → export 202 + done + same rows; list 422 → export 422; list 403/404 → export 403
 * (or, for a filter naming a record outside the scope, a done export with no data rows), never 5xx.
 * FAILS today: POST /api/v1/exports does not exist (404).
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

require_once __DIR__.'/ExportsSupport.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->x = expWorld();
});

it('EXP: (1) exported rows and values == the list API for this viewer and filters', function (string $case, string $viewer) {
    [$key, $filtersFn, $apiFn, $rowKey] = expCases()[$case];
    $user = expViewer($this->x, $viewer);
    $filters = $filtersFn($this->x, $user);
    [$path, $query] = $apiFn($filters);
    $api = expApi($user, $path, $query);

    $post = expPost($user, $key, $filters);
    expect($post->status())->toBeLessThan(500, "EXP {$case}/{$viewer}: 5xx");

    if ($viewer === 'sysadmin') { // (exports plan matrix): the system admin exports settings / audit lists only → 403 on all 13 list keys
        expect($post->status())->toBe(403, "EXP {$case}/sysadmin: the system admin may not export {$key}");

        return;
    }

    if ($api['status'] === 422) {
        expect($post->status())->toBe(422, "EXP {$case}/{$viewer}: the list refuses these filters (422), the export must too");

        return;
    }

    if ($api['status'] !== 200) {
        // A.18 (2026-11-25): an employee outside the viewer's scope answers 404 on the list and on the export probe.
        if ($post->status() === 403 || ($post->status() === 404 && $api['status'] === 404)) {
            return;
        }
        expect($post->status())->toBe(202, "EXP {$case}/{$viewer}: list answers {$api['status']}, export must be 403 or empty, got {$post->status()}");
        $id = (string) $post->json('data.id');
        Sanctum::actingAs($user);
        expect($this->getJson("/api/v1/exports/{$id}")->json('data.status'))->toBe('done');
        expect(expDataRows(expDownload($user, $id)))->toBe([], "EXP {$case}/{$viewer}: the viewer may not open this list, the export has rows");

        return;
    }

    expect($post->status())->toBe(202, "EXP {$case}/{$viewer}: the list is allowed (200), the export must be 202: ".$post->getContent());
    expect($post->json('data.status'))->toBe('queued');
    $id = (string) $post->json('data.id');
    Sanctum::actingAs($user);
    expect($this->getJson("/api/v1/exports/{$id}")->json('data.status'))->toBe('done');
    $file = expDownload($user, $id);

    expAssertSameRows($file, $api['rows'], $rowKey, "{$case}/{$viewer}");

    // Nothing the list hides from this viewer may be in the file.
    $text = expAllText($file);
    foreach (expSensitiveNeedles($this->x) as $needle) {
        if (! str_contains($api['body'], $needle)) {
            expect(str_contains($text, $needle))->toBeFalse("EXP {$case}/{$viewer}: the export reveals \"{$needle}\", which the list hides");
        }
    }

    // F6 / C5: salary only for HR, and the viewer's own salary on their own rows.
    if (in_array($key, ['employees', 'contracts'], true) && $viewer !== 'hr') {
        foreach ($this->x->salary as $employeeId => $amount) {
            if ($employeeId !== $user->employee_id) {
                expect(str_contains($text, $amount))->toBeFalse("EXP {$case}/{$viewer}: another employee's salary in a non-HR export");
            }
        }
    }

    // H-17: managers / CEO / Deputy never see the restricted type in leave exports.
    if ($key === 'leave_requests' && in_array($viewer, ['dept_head', 'ceo', 'deputy'], true)) {
        foreach (array_filter([$this->x->sick->id, $this->x->sick->name_ar, $this->x->sick->name_en]) as $needle) {
            expect(str_contains($text, (string) $needle))->toBeFalse("EXP {$case}/{$viewer}: restricted leave type revealed ({$needle})");
        }
    }
})->with(array_keys(expCases()))->with(EXP_VIEWERS);

it('EXP: (1) restricted leave is exported as "Leave" to the department head, by type name to HR', function () {
    $dh = expViewer($this->x, 'dept_head');
    $file = expDownload($dh, expRun($dh, 'leave_requests', []));
    $text = expAllText($file);
    expect(str_contains($text, __('leave.generic_type')))->toBeTrue('EXP: the restricted leave is not shown as "Leave"')
        ->and(str_contains($text, (string) $this->x->sick->name_ar))->toBeFalse();

    $hr = expViewer($this->x, 'hr');
    $hrText = expAllText(expDownload($hr, expRun($hr, 'leave_requests', [])));
    expect(str_contains($hrText, (string) $this->x->sick->name_ar) || str_contains($hrText, (string) $this->x->sick->name_en))->toBeTrue();
});

it('EXP: (1) salary columns: HR sees an employee\'s salary; the employee sees only their own (C5); others none', function () {
    $w = $this->x->w;
    $own = $this->x->salary[$w->employee->employee_id];

    $hr = expViewer($this->x, 'hr');
    expect(str_contains(expAllText(expDownload($hr, expRun($hr, 'contracts', ['employee_id' => $w->employee->employee_id]))), $own))
        ->toBeTrue('EXP: HR contracts export lacks the salary');

    $emp = expViewer($this->x, 'employee');
    expect(str_contains(expAllText(expDownload($emp, expRun($emp, 'contracts', ['employee_id' => $w->employee->employee_id]))), $own))
        ->toBeTrue('EXP: the employee\'s own contracts export lacks their own salary (C5)');

    foreach (['ceo', 'deputy', 'dept_head'] as $viewer) {
        $u = expViewer($this->x, $viewer);
        $r = expPost($u, 'employees', []);
        if ($r->status() === 403) {
            continue;
        }
        expect($r->status())->toBe(202);
        $text = expAllText(expDownload($u, (string) $r->json('data.id')));
        foreach ($this->x->salary as $employeeId => $amount) {
            if ($employeeId !== $u->employee_id) {
                expect(str_contains($text, $amount))->toBeFalse("EXP: {$viewer} employees export holds another employee's salary");
            }
        }
    }
});

it('EXP: (1) a known list the viewer may not open → 403', function (string $viewer, string $list, array $filters) {
    expect(expPost(expViewer($this->x, $viewer), $list, $filters)->status())->toBe(403);
})->with([
    'employee → employees' => ['employee', 'employees', []],
    'storekeeper → employees' => ['storekeeper', 'employees', []],
    'sysadmin → leave_requests' => ['sysadmin', 'leave_requests', []],
    'dept_head → contracts (all, F5)' => ['dept_head', 'contracts', []],
    'ceo → contracts (all, F5)' => ['ceo', 'contracts', []],
]);

it('EXP: (1) an unknown list key → 422 on `list`, for every account type', function (string $viewer) {
    expPost(expViewer($this->x, $viewer), 'no_such_list', [])->assertUnprocessable()->assertJsonValidationErrors(['list']);
})->with(EXP_VIEWERS);

it('EXP: (Q6) no audit-log export: `audit_logs` / `audit-logs` → 422 unknown, for every account type', function (string $viewer) {
    foreach (['audit_logs', 'audit-logs'] as $list) {
        expPost(expViewer($this->x, $viewer), $list, [])->assertUnprocessable()->assertJsonValidationErrors(['list']);
    }
})->with(EXP_VIEWERS);
