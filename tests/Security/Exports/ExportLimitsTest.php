<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (Phase 10, PHASE_10_PLAN §6 item 4 "huge exports (memory, disk, denial of service)"; owner decisions
 * Q4 (always queued) and Q5 (b) max 50,000 rows, (c) 5 exports per user per 10 minutes, (d) 2 running at a time).
 * (b) Scenario: HR exports more than 50,000 employees. SAFE: the export FAILS (status `failed`, error_code
 *     `row_limit_exceeded` (ASSUMPTION on the code name)), no partial file (download-link → 409, no file under
 *     exports/{user}/), "export failed" to the requester only, no mail. Rows are built cheaply: 50,001 employees
 *     bulk-inserted with DB::table()->insert in chunks of 1,000 (a clone of a factory row with unique columns changed).
 * (c) Scenario: a user floods POST exports. SAFE: the 6th POST within 10 minutes → 429; another user unaffected; after
 *     10 minutes allowed again.
 * (d) Scenario: a user starts many heavy exports at once. SAFE (auditor decision): a 3rd export WAITS (202, status stays
 *     `queued` and does not run while two of the user's exports are `running`); not 429. Two running exports are
 *     simulated by inserting exports rows (ASSUMPTION: table / columns per §6 item 1).
 * FAILS today: POST /api/v1/exports does not exist (404); the exports table does not exist.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;

require_once __DIR__.'/ExportsSupport.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->x = expWorld();
    $this->hr = expViewer($this->x, 'hr');
});

it('EXP: (Q5b) more than 50,000 rows → the export fails with row_limit_exceeded, no partial file, failure notified to the requester only', function () {
    $template = (array) DB::table('employees')->where('id', Employee::factory()->inDepartment($this->x->w->ops)->create()->id)->first();
    $rows = [];
    for ($i = 0; $i < 50001; $i++) {
        $rows[] = [...$template, 'id' => (string) Str::uuid(), 'employee_number' => 'RC'.$i, 'fingerprint_id' => null,
            'national_id_number' => null, 'email' => null];
        if (count($rows) === 1000) {
            DB::table('employees')->insert($rows);
            $rows = [];
        }
    }
    if ($rows !== []) {
        DB::table('employees')->insert($rows);
    }
    expect(DB::table('employees')->count())->toBeGreaterThan(50000);

    Notification::fake();
    $r = expPost($this->hr, 'employees', []);
    expect($r->status())->toBe(202, 'EXP: the export is queued (Q4); the row cap is enforced by the job: '.$r->getContent());
    $id = (string) $r->json('data.id');

    Sanctum::actingAs($this->hr);
    $this->getJson("/api/v1/exports/{$id}")->assertOk()->assertJsonPath('data.status', 'failed');
    expect(DB::table('exports')->where('id', $id)->value('error_code'))->toBe('row_limit_exceeded');
    expLink($this->hr, $id)->assertStatus(409);
    expect(Storage::disk('local')->allFiles("exports/{$this->hr->id}"))->toBe([], 'EXP: a partial export file was kept');

    expAssertRequesterOnlyNoMail($this->hr, [$this->x->w->employee->employee->full_name_ar]);
});

it('EXP: (Q5c) at most 5 exports per user per 10 minutes: the 6th → 429; another user unaffected; allowed again after 10 minutes', function () {
    Queue::fake();
    for ($i = 1; $i <= 5; $i++) {
        expect(expPost($this->hr, 'employees', [])->status())->toBe(202, "EXP: export #{$i} refused");
    }
    expect(expPost($this->hr, 'employees', [])->status())->toBe(429, 'EXP: the 6th export in 10 minutes is accepted');
    expect(expPost($this->x->w->admin->fresh(), 'employees', [])->status())->toBe(202, 'EXP: another user is throttled too');

    $this->travel(10)->minutes();
    $this->travel(1)->seconds();
    expect(expPost($this->hr, 'employees', [])->status())->toBe(202, 'EXP: still throttled after 10 minutes');
});

it('EXP: (Q5d) with 2 exports running, a 3rd is accepted (202) but waits: still `queued` right after POST', function () {
    expInsertExportRow($this->hr, 'running');
    expInsertExportRow($this->hr, 'running');

    $r = expPost($this->hr, 'employees', []);
    expect($r->status())->toBe(202, 'EXP: the 3rd export must wait, not be refused');
    $id = (string) $r->json('data.id');
    Sanctum::actingAs($this->hr);
    $this->getJson("/api/v1/exports/{$id}")->assertOk()->assertJsonPath('data.status', 'queued');
    expect(Storage::disk('local')->allFiles("exports/{$this->hr->id}"))->toBe([]);

    // Another user's exports are not held back by HR's running ones.
    $admin = $this->x->w->admin->fresh();
    expRun($admin, 'employees', []);
});
