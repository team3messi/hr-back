<?php

declare(strict_types=1);

/*
 * BYPASS PROBE. Target: tests/Security/Exports/. Q5(c) 5 exports per user per 10 minutes.
 * Code: src/Modules/Exports/Actions/RequestExport.php:55-91 — RateLimiter::tooManyAttempts() is checked BEFORE the
 * (slow) probe of the list route, but RateLimiter::hit() only runs AFTER the probe + insert + audit. Parallel POSTs that
 * all arrive while the first probe is running all see 0 attempts and are all accepted (check-then-act race).
 * Simulation (deterministic, no threads): a RouteMatched listener issues a further RequestExport for the same user
 * while each probe is inside the employees route, i.e. "another request arrives during the probe", 7 levels deep.
 * SAFE: at most 5 exports accepted for the user in the window (an atomic reserve/hit before the probe, or a lock).
 * Second test (guard): the limit is per user across lists, formats and reports (the 6th is 429 whatever it is).
 */

use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Modules\Exports\Actions\RequestExport;
use Modules\Exports\Enums\ExportFormat;
use Modules\Exports\Enums\ExportList;

require_once __DIR__.'/ExportsSupport.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->x = expWorld();
    $this->hr = expViewer($this->x, 'hr');
});

it('BYPASS Q5c: concurrent POST exports arriving during the probe all pass the limiter (more than 5 accepted)', function () {
    Queue::fake();
    $hr = $this->hr;
    $depth = 0;
    Event::listen(RouteMatched::class, function (RouteMatched $e) use ($hr, &$depth): void {
        if ($e->request->path() !== 'api/v1/employees' || $depth >= 7) {
            return;
        }
        $depth++;
        try {
            app(RequestExport::class)->handle($hr, ExportList::Employees, ExportFormat::Xlsx, []);
        } catch (Throwable) {
            // a 429 here is the safe outcome
        }
    });

    $r = expPost($hr, 'employees', []);
    expect($r->status())->toBeIn([202, 429]);

    $accepted = DB::table('exports')->where('user_id', $hr->id)->count();
    expect($accepted)->toBeLessThanOrEqual(5, "BYPASS Q5c: {$accepted} exports accepted in one 10-minute window (requests overlapping the probe)");
});

it('BYPASS Q5c guard: the limit is per user across list keys, formats and reports', function () {
    Queue::fake();
    $calls = [
        ['employees', [], 'xlsx'], ['employees', [], 'pdf'], ['contracts', [], 'xlsx'],
        ['report_headcount', [], 'pdf'], ['report_contracts_ending', ['days' => 30], 'xlsx'],
    ];
    foreach ($calls as $i => [$list, $filters, $format]) {
        expect(expPost($this->hr, $list, $filters, $format)->status())->toBe(202, "setup: export #{$i} ({$list}/{$format}) refused");
    }
    expect(expPost($this->hr, 'leave_requests', [], 'pdf')->status())->toBe(429, 'BYPASS Q5c: a 6th export with another list/format is accepted');
    expect(expPost($this->hr, 'report_leave_balances', [], 'xlsx')->status())->toBe(429, 'BYPASS Q5c: a 6th export as a report is accepted');
});
