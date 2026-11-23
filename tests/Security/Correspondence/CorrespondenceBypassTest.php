<?php

declare(strict_types=1);

/*
 * BYPASS PROBES (correspondence FULL review: the developer module, the developer export + widget; security review, 2026-11-23).
 * Untagged probes that pass are guards; a failing one is a finding and stays tagged.
 * (1) in_reply_to_id naming a letter the registering HR member may NOT see answers exactly like an unknown id (no
 * existence oracle) and never links to it;
 * (2) the `replies` list of a visible letter never shows a confidential reply concerning the viewer;
 * (3) a concerned person gets 404 (before any 403 / 422) on every write endpoint of the letter;
 * (4) an export filter (q) never reaches a letter concerning the exporter;
 * (5) pick: a future letter_date → 422.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Reader\XLSX\Reader;

require_once __DIR__.'/CorrespondenceSupport.php';
require_once dirname(__DIR__).'/Exports/ExportsSupport.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    Storage::fake('local');
    $this->travelTo('2026-11-23 10:00:00');
    $this->w = coWorld();
    [$this->hidden] = coRegister($this->w->hr, ['is_confidential' => true, 'subject' => 'COBYPASSHIDDEN', 'concerns' => [$this->w->admin->employee_id]]);
});

it('PROBE (1): a reply to a letter the HR member cannot see answers like an unknown id and never links to it', function () {
    $body = fn (string $ref): array => ['direction' => 'outgoing', 'letter_date' => '2026-11-22', 'counterparty' => 'X', 'subject' => 'reply', 'is_confidential' => false, 'in_reply_to_id' => $ref];
    $hidden = coCall($this->w->admin, 'POST', '/api/v1/correspondence', $body($this->hidden));
    $unknown = coCall($this->w->admin, 'POST', '/api/v1/correspondence', $body((string) str()->uuid7()));
    expect($hidden->status())->toBe($unknown->status(), "PROBE (1): a hidden letter answers {$hidden->status()}, an unknown id {$unknown->status()} (existence oracle)");
    if ($hidden->status() === 201) {
        expect(DB::table('correspondence')->where('id', $hidden->json('data.id'))->value('in_reply_to_id'))->toBeNull('PROBE (1): the reply links to a letter its author cannot see');
    }
});

it('PROBE (2): a visible letter\'s replies never show a confidential reply concerning the viewer', function () {
    [$in] = coRegister($this->w->hr);
    [$out] = coRegister($this->w->hr, ['direction' => 'outgoing', 'in_reply_to_id' => $in, 'is_confidential' => true, 'concerns' => [$this->w->admin->employee_id]]);
    $data = (array) coCall($this->w->admin, 'GET', "/api/v1/correspondence/{$in}")->assertOk()->json('data');
    expect(in_array($out, collect($data['replies'] ?? [])->pluck('id')->all(), true))->toBeFalse('PROBE (2): the concerned HR member sees the confidential reply in `replies`');
});

it('PROBE (3): a concerned person gets 404 first on every write endpoint', function () {
    $fail = [];
    foreach ([['PATCH', '', ['subject' => 'x']], ['POST', '/assign', ['user_ids' => [$this->w->employee->id]]], ['POST', '/unassign', ['user_ids' => [$this->w->employee->id]]],
        ['POST', '/status', ['status' => 'in_progress']], ['POST', '/comments', ['body' => 'x']], ['POST', '/attachments', []]] as [$m, $suffix, $body]) {
        $s = coCall($this->w->admin, $m, "/api/v1/correspondence/{$this->hidden}{$suffix}", $body)->status();
        if ($s !== 404) {
            $fail[] = "{$m} {$suffix}: {$s}";
        }
    }
    expect($fail)->toBe([], "PROBE (3):\n".implode("\n", $fail));
});

it('PROBE (4): an export filtered by q never reaches a letter concerning the exporter', function () {
    $r = expPost($this->w->admin, 'correspondence', ['q' => 'COBYPASSHIDDEN']);
    if ($r->status() !== 202) {
        expect($r->status())->toBeIn([403, 422]);

        return;
    }
    $path = expDownload($this->w->admin, (string) $r->json('data.id'));
    $reader = new Reader;
    $reader->open($path);
    $text = '';
    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $text .= implode('|', array_map(fn (mixed $v): string => $v instanceof DateTimeInterface ? $v->format('Y-m-d') : (string) $v, $row->toArray()));
        }
    }
    $reader->close();
    expect(str_contains($text, 'COBYPASSHIDDEN'))->toBeFalse('PROBE (4): the filtered export reached the letter concerning the exporter');
});

it('PROBE (5): a future letter_date is refused', function () {
    expect(coCall($this->w->hr, 'POST', '/api/v1/correspondence', ['direction' => 'incoming', 'letter_date' => '2026-12-30', 'counterparty' => 'X', 'subject' => 'X', 'is_confidential' => false])->status())->toBe(422);
});
