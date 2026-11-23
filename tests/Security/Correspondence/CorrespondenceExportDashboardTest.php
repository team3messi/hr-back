<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (the decisions X1, X2 + C4 + the decided pins, FULL tier, security review, 2026-11-23).
 * Target: tests/Security/Correspondence/. Written from the plan only (not from the implementation). Picks: CorrespondenceSupport.php.
 * - X1: the correspondence register exports through the Exports module (key `correspondence`) for HR, the CEO and the
 * Deputy only; the file holds exactly the exporter's visible letters (never one concerning the exporter), text cells
 * formula-escaped;
 * - X2 / decided: HR's dashboard `letters_overdue` == the total of its link (correspondence?overdue=1) as the viewer,
 * and never counts a letter concerning that HR member.
 * Tagged: fails today (no correspondence).
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Reader\XLSX\Reader;

require_once __DIR__.'/CorrespondenceSupport.php';
require_once dirname(__DIR__).'/Exports/ExportsSupport.php';

function cxCells(string $path): string
{
    $reader = new Reader;
    $reader->open($path);
    $cells = [];
    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            array_push($cells, ...array_map(fn (mixed $v): string => $v instanceof DateTimeInterface ? $v->format('Y-m-d') : (string) $v, $row->toArray()));
        }
    }
    $reader->close();

    return implode(' | ', $cells);
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    Storage::fake('local');
    $this->travelTo('2026-11-23 10:00:00');
    $this->w = coWorld();
    [$this->plain] = coRegister($this->w->hr, ['subject' => 'COEXPPLAIN', 'counterparty' => '=HYPERLINK("http://evil.test","x")', 'due_on' => '2026-11-20']);
    [$this->conf] = coRegister($this->w->hr, ['is_confidential' => true, 'subject' => 'COEXPCONF', 'due_on' => '2026-11-20', 'concerns' => [$this->w->admin->employee_id]]);
    coAssign($this->w->hr, $this->plain, [$this->w->employee])->assertOk();
    coAssign($this->w->hr, $this->conf, [$this->w->employee])->assertOk();
});

it('CORR (X1): only HR, the CEO and the Deputy export the register; assignees and everyone else 403', function () {
    foreach (['hr', 'ceo', 'deputy'] as $who) {
        expect(expPost($this->w->{$who}, 'correspondence', [])->status())->toBe(202, "X1: {$who} cannot export the register");
        $this->travel(11)->minutes();
    }
    foreach (['employee', 'itManager', 'opsWorker', 'sysadmin'] as $who) {
        expect(expPost($this->w->{$who}, 'correspondence', [])->status())->toBe(403, "X1: {$who} exported the register");
    }
});

it('CORR (X1, C4): the export holds the exporter\'s visible letters only (never one concerning it), formula-escaped', function () {
    $hrCells = cxCells(expDownload($this->w->hr, expRun($this->w->hr, 'correspondence', [])));
    expect(str_contains($hrCells, 'COEXPPLAIN'))->toBeTrue()->and(str_contains($hrCells, 'COEXPCONF'))->toBeTrue();
    $this->travel(11)->minutes();
    $adminCells = cxCells(expDownload($this->w->admin, expRun($this->w->admin, 'correspondence', [])));
    expect(str_contains($adminCells, 'COEXPPLAIN'))->toBeTrue()
        ->and(str_contains($adminCells, 'COEXPCONF'))->toBeFalse('C4: the concerned HR member exports the confidential letter about it');
    expect(preg_match('/(^| \| )[=+\-@]/u', $hrCells))->toBe(0, 'X1: a text cell starts with a formula character');
});

it('CORR (X2): HR\'s letters_overdue equals its linked list as the viewer and never counts a letter concerning that HR member', function () {
    $fail = [];
    foreach (['hr' => 2, 'admin' => 1] as $who => $want) {
        $u = $this->w->{$who};
        coAs($u);
        $widget = collect((array) test()->getJson('/api/v1/dashboard')->assertOk()->json('data.widgets'))->firstWhere('key', 'letters_overdue');
        if ($widget === null) {
            $fail[] = "{$who}: no letters_overdue widget";

            continue;
        }
        coAs($u);
        $total = test()->getJson((string) $widget['link'])->json('meta.total');
        if ((int) $widget['value'] !== (int) $total || (int) $total !== $want) {
            $fail[] = "{$who}: letters_overdue = {$widget['value']}, its list {$total}, expected {$want}";
        }
    }
    expect($fail)->toBe([], "X2:\n".implode("\n", $fail));
});
