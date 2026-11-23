<?php

declare(strict_types=1);

/*
 * BYPASS PROBE (security review, re-verification of the developer download re-check). Target: tests/Security/Exports/.
 * Fix under review: ServeExportFile::stillGiven compares the stored row ids with a fresh read; the file is served when
 * every row is still given. Rows are not fields: the same rows can be visible with FEWER fields after a role change.
 * Scenario: the GM head also holds HR, exports leave_requests (HR sees the restricted sick type and its reason).
 * HR is then revoked: as GM head they still see the same rows (IT is under GM), but no longer the restricted fields.
 * SAFE: 403 at download, or the file no longer carries the restricted type or reason (never the stale HR-only fields).
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Enums\Role;

require_once __DIR__.'/ExportsSupport.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->x = expWorld();
});

it('BYPASS: after HR is revoked, a leave export built with HR-only fields is not served with those fields', function () {
    $head = $this->x->w->gmManager->fresh();
    $head->assignRole(Role::Hr->value);
    $head = $head->fresh();

    $id = expRun($head, 'leave_requests', []);
    expect(expAllText(expDownload($head, $id)))->toContain($this->x->reasonMarker); // setup: HR sees the reason

    $head->removeRole(Role::Hr->value);
    $head = $head->fresh();
    Sanctum::actingAs($head);
    $now = expApi($head, 'leave-requests', []);
    expect($now['status'])->toBe(200)
        ->and($now['body'])->not->toContain($this->x->reasonMarker, 'setup: the head (no HR) still sees the restricted reason in the list');

    $file = expFetch(expLinkUrl(expLink($head, $id)->assertOk()));
    if ($file->status() === 403) {
        return;
    }
    $path = tempnam(sys_get_temp_dir(), 'exp').'.xlsx';
    file_put_contents($path, expBody($file));
    expect(expAllText($path))->not->toContain($this->x->reasonMarker, 'BYPASS: HR-only fields served after HR was revoked');
});
