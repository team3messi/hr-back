<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (the decisions items 1, 4 and item 5 bullet 6; the API contract (docs/DECISIONS.md); owner decision Q4).
 * Scenario: row values or filter values copied into the queued job (and so into jobs / failed_jobs payloads), or into
 * the audit log.
 * SAFE: every export is queued (202, no synchronous path: with a fake queue the export stays `queued` and one job is
 * pushed); the job's serialized payload holds the export id and none of the row or filter values; audit_logs gets one
 * `export.requested` row (meta: list, format, filters, row_count) and one `export.downloaded` row per download, never a
 * row value (a known employee name is absent from the whole audit_logs table).
 * Contract note: the audit "event" is the audit_logs.action column; filters are stored in the exports row (validated,
 * normalised) and the job reads them from there. `row_count` may be filled when the export finishes (the meta of
 * export.requested then carries it once known: asserted only as a present key).
 * FAILS today: POST /api/v1/exports does not exist (404).
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;

require_once __DIR__.'/ExportsSupport.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->x = expWorld();
    $this->hr = expViewer($this->x, 'hr');
    $this->marker = 'ZZQEXPMARKER';
    $this->markedName = $this->marker.' Employee';
    Employee::factory()->inDepartment($this->x->w->it)->create(['full_name_ar' => $this->markedName, 'full_name_en' => $this->markedName]);
});

it('EXP: (6)(Q4) the export is always queued; the job payload holds only the export id', function () {
    Queue::fake();
    $r = expPost($this->hr, 'employees', ['search' => $this->marker, 'department_id' => $this->x->w->it->id]);
    expect($r->status())->toBe(202)->and($r->json('data.status'))->toBe('queued');
    $id = (string) $r->json('data.id');

    $jobs = collect(Queue::pushedJobs())->flatten(1);
    expect($jobs)->toHaveCount(1, 'EXP: exactly one export job is pushed');
    $payload = serialize($jobs->first()['job']);
    expect($payload)->toContain($id)
        ->not->toContain($this->marker)               // filter value / row value
        ->not->toContain($this->x->w->it->id)         // filter value
        ->not->toContain($this->x->w->employee->employee->full_name_ar);

    Sanctum::actingAs($this->hr);
    $this->getJson("/api/v1/exports/{$id}")->assertOk()->assertJsonPath('data.status', 'queued');
});

it('EXP: (6) failed_jobs / jobs never hold row or filter values', function () {
    $id = expRun($this->hr, 'employees', ['search' => $this->marker]);
    foreach (['jobs', 'failed_jobs'] as $table) {
        if (DB::getSchemaBuilder()->hasTable($table)) {
            expect(DB::table($table)->where('payload', 'like', '%'.$this->marker.'%')->count())->toBe(0);
        }
    }
    expect($id)->not->toBe('');
});

it('EXP: (6) audit: one export.requested (list, format, filters, row_count) and one export.downloaded per download, no values', function () {
    $id = expRun($this->hr, 'employees', ['search' => $this->marker]);
    expDownload($this->hr, $id);
    expDownload($this->hr, $id);

    $requested = DB::table('audit_logs')->where('action', 'export.requested')->get();
    expect($requested)->toHaveCount(1);
    $row = $requested->first();
    expect($row->actor_user_id)->toBe($this->hr->id);
    $meta = json_decode((string) $row->meta, true);
    expect($meta)->toBeArray()->toHaveKeys(['list', 'format', 'filters', 'row_count'])
        ->and($meta['list'])->toBe('employees')
        ->and($meta['format'])->toBe('xlsx');

    expect(DB::table('audit_logs')->where('action', 'export.downloaded')->count())->toBe(2);

    // No row value anywhere in the audit log (the marker is only in the filter, which IS audited: check the full name).
    $exportRows = DB::table('audit_logs')->where('action', 'like', 'export.%')->get()->map(fn ($r) => json_encode($r, JSON_UNESCAPED_UNICODE))->implode("\n");
    // Scoped to the export's own rows (the marked employee's normal Auditable "created" row is not the export's doing).
    expect(str_contains($exportRows, $this->markedName))->toBeFalse('EXP: a row value (employee name) in an export.* audit row')
        ->and(str_contains($exportRows, $this->x->w->employee->employee->full_name_ar))->toBeFalse();
});
