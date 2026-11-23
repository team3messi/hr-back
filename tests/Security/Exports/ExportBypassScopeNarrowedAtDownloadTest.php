<?php

declare(strict_types=1);

/*
 * BYPASS PROBE. Target: tests/Security/Exports/. export decision item 2 ("re-checks at download: … still allowed to that
 * list") and item 4 ("permissions removed between request and download"; "a filter outside the scope → empty or 403").
 * Code: src/Modules/Exports/Actions/ServeExportFile.php:43-46 — the download re-check is only "the first page of the list
 * with the stored filters answers 200". GET employees answers 200 with an EMPTY page for a department filter outside
 * the viewer's subtree (src/Modules/Employees/Actions/ListEmployees.php:38-42), and 200 for a narrower subtree, so a
 * file built while the scope was wider is still served after the scope shrank, for the rest of its 24 h.
 * Scenario A (filter now outside the scope): the GM head exports employees with department_id = IT (IT is under GM);
 * IT is then moved out of GM. The head's list for department_id = IT is now empty (or closed), but the file with the
 * IT employees still downloads.
 * Scenario B (scope narrowed, no filter) — POLICY QUESTION for the project/owner: same, without a filter.
 * SAFE: 403 at download once the stored filters no longer give the requester those rows (e.g. compare the file's row
 * ids with a fresh read, or re-run, or refuse when the scope changed); never the stale rows.
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

require_once __DIR__.'/ExportsSupport.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->x = expWorld();
    $this->head = $this->x->w->gmManager->fresh();
    $this->itName = (string) $this->x->w->employee->employee->full_name_ar;
});

it('BYPASS: a department filter that left the head\'s subtree after the export still downloads the old rows', function () {
    $id = expRun($this->head, 'employees', ['department_id' => $this->x->w->it->id]);
    expect(expAllText(expDownload($this->head, $id)))->toContain($this->itName); // setup: the file holds IT employees

    $this->x->w->it->update(['parent_id' => null]); // IT leaves GM: no longer in the head's scope
    $api = expApi($this->head->fresh(), 'employees', ['department_id' => $this->x->w->it->id]);
    expect($api['status'] !== 200 || $api['rows'] === [])->toBeTrue('setup: the head still lists IT employees');

    $url = expLinkUrl(expLink($this->head->fresh(), $id)->assertOk());
    $file = expFetch($url);
    expect($file->status())->toBe(403, 'BYPASS: the file with rows now outside the requester\'s scope is still served ('
        .$file->status().'); the list for the same filters answers '.$api['status'].' with '.count($api['rows']).' rows');
});

it('BYPASS (policy): after the head\'s subtree shrank, the unfiltered export still serves the removed department\'s rows', function () {
    $id = expRun($this->head, 'employees', []);
    expect(expAllText(expDownload($this->head, $id)))->toContain($this->itName);

    $this->x->w->it->update(['parent_id' => null]);
    Sanctum::actingAs($this->head->fresh());
    $now = expApi($this->head->fresh(), 'employees', []);
    expect(collect($now['rows'])->pluck('id')->all())->not->toContain($this->x->w->employee->employee_id);

    $file = expFetch(expLinkUrl(expLink($this->head->fresh(), $id)->assertOk()));
    if ($file->status() === 403) {
        return;
    }
    $path = tempnam(sys_get_temp_dir(), 'exp').'.xlsx';
    file_put_contents($path, expBody($file));
    expect(expAllText($path))->not->toContain($this->itName, 'BYPASS (policy): stale out-of-scope rows served after the scope shrank');
});
