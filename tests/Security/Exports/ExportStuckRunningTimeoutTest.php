<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (lead decision, 2026-11-22). Target: tests/Security/Exports/.
 * An export left `running` after a worker crash blocked its requester (self-DoS through the running cap).
 * Decision: `exports:expire` marks a `running` export older than 30 minutes as `failed` with error_code `timeout`.
 * SAFE: a 31-minute-old running export becomes failed/timeout; a 10-minute-old one stays running; a done export is
 * untouched by this rule.
 */

use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Modules\Exports\Actions\RunExport;
use Modules\Exports\Models\Export;

require_once __DIR__.'/ExportsSupport.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->x = expWorld();
    $this->hr = expViewer($this->x, 'hr');
});

it('stuck exports: exports:expire marks a running export older than 30 minutes as failed (timeout)', function () {
    $old = now()->subMinutes(31);
    $stuck = expInsertExportRow($this->hr, 'running', ['created_at' => $old, 'updated_at' => $old, 'started_at' => $old]);
    $recent = expInsertExportRow($this->hr, 'running', ['created_at' => now()->subMinutes(10), 'updated_at' => now()->subMinutes(10), 'started_at' => now()->subMinutes(10)]);

    Artisan::call('exports:expire');

    $row = DB::table('exports')->where('id', $stuck)->first();
    expect($row->status)->toBe('failed', 'stuck export still '.$row->status)
        ->and($row->error_code)->toBe('timeout')
        ->and(DB::table('exports')->where('id', $recent)->value('status'))->toBe('running');
});

it('stuck exports bypass: a job still building when the sweep times it out cannot flip it back to done', function () {
    Queue::fake();
    $r = expPost($this->hr, 'employees', []);
    expect($r->status())->toBe(202);
    $id = (string) $r->json('data.id');

    $fired = false;
    Event::listen(RouteMatched::class, function () use (&$fired): void {
        if ($fired) {
            return;
        }
        $fired = true;
        test()->travel(31)->minutes(); // the worker stalls; the scheduled sweep runs meanwhile
        Artisan::call('exports:expire');
    });

    app(RunExport::class)->handle(Export::query()->findOrFail($id), 'en');

    $row = DB::table('exports')->where('id', $id)->first();
    expect($fired)->toBeTrue('setup: the build never went through a list route (probe did not interleave)')
        ->and($row->status)->toBe('failed', 'stuck exports: the late job flipped a timed-out export to '.$row->status)
        ->and($row->error_code)->toBe('timeout');
    if (is_string($row->file_path ?? null)) {
        expect(Storage::disk('local')->exists($row->file_path))->toBeFalse('the late file was kept');
    }
});
