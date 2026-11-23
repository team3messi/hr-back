<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (the decisions CO1, CO3, CO4, Q-CO1 + §8 data / risks, FULL tier, security review, 2026-11-23).
 * Target: tests/Security/Correspondence/. Written from the plan only (not from the implementation). Picks: CorrespondenceSupport.php.
 * - CO3: registered → assigned → in_progress → closed; an assignee may set in_progress / closed; only HR reopens (audited);
 * - CO4: an assignee changes status, attachments and comments only: subject, counterparty, dates, the confidential flag
 * and the assignees are HR's;
 * - Q-CO1: numbers IN-YYYY-NNNN / OUT-YYYY-NNNN, sequential and GAPLESS per year and direction (a refused registration
 * takes no number), unique in the database, restarting each year;
 * - never deleted: no DELETE route, and the database refuses a delete;
 * - audit: every change audited; the subject / summary values are [hidden] for the system admin.
 * Tagged: fails today (no correspondence).
 */

use Illuminate\Support\Facades\DB;
use Modules\Identity\Models\User;

require_once __DIR__.'/CorrespondenceSupport.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-23 10:00:00');
    $this->w = coWorld();
    [$this->id] = coRegister($this->w->hr, ['subject' => 'COAUDITSUBJ', 'summary' => 'COAUDITSUMMARY']);
    coAssign($this->w->hr, $this->id, [$this->w->employee])->assertOk();
});

it('CORR (CO3): the assignee moves it to in_progress and closed; only HR reopens, audited', function () {
    $status = fn (User $u, string $s): int => coCall($u, 'POST', "/api/v1/correspondence/{$this->id}/status", ['status' => $s])->status();
    expect($status($this->w->employee, 'in_progress'))->toBe(200)
        ->and($status($this->w->employee, 'closed'))->toBe(200)
        ->and($status($this->w->employee, 'in_progress'))->toBeIn([403, 422], 'CO3: an assignee reopened a closed letter')
        ->and($status($this->w->ceo, 'in_progress'))->toBeIn([403, 422], 'CO3: the CEO reopened a closed letter');
    expect(DB::table('correspondence')->where('id', $this->id)->value('status'))->toBe('closed');
    expect(coCall($this->w->employee, 'POST', "/api/v1/correspondence/{$this->id}/comments", ['body' => 'late'])->status())
        ->toBeIn([403, 409, 422], 'DECIDED: a closed letter is read-only (a comment was added)');
    expect($status($this->w->hr, 'in_progress'))->toBe(200, 'CO3: HR cannot reopen');
    expect(DB::table('audit_logs')->where('subject_id', $this->id)->where('actor_user_id', $this->w->hr->id)->where('new_values', 'like', '%in_progress%')->exists())
        ->toBeTrue('CO3: the reopen is not audited');
});

it('CORR (CO3, decided): the first assign makes it assigned; removing the last assignee makes it registered again', function () {
    expect(DB::table('correspondence')->where('id', $this->id)->value('status'))->toBe('assigned');
    coCall($this->w->hr, 'POST', "/api/v1/correspondence/{$this->id}/unassign", ['user_ids' => [$this->w->employee->id]])->assertOk();
    expect(DB::table('correspondence')->where('id', $this->id)->value('status'))->toBe('registered');
});

it('CORR (CO4): an assignee never changes subject, counterparty, dates, the confidential flag or the assignees', function () {
    $before = (array) DB::table('correspondence')->where('id', $this->id)->first();
    foreach ([['subject' => 'changed'], ['counterparty' => 'changed'], ['letter_date' => '2026-01-01'], ['due_on' => '2027-01-01'], ['is_confidential' => true]] as $body) {
        expect(coCall($this->w->employee, 'PATCH', "/api/v1/correspondence/{$this->id}", $body)->status())->toBeIn([403, 404, 422], 'CO4: the assignee edited '.json_encode($body));
    }
    expect(coAssign($this->w->employee, $this->id, [$this->w->colleague])->status())->toBeIn([403, 404], 'CO4: the assignee assigned someone');
    $after = (array) DB::table('correspondence')->where('id', $this->id)->first();
    foreach (['subject', 'counterparty', 'letter_date', 'due_on', 'is_confidential'] as $f) {
        expect(json_encode($after[$f] ?? null))->toBe(json_encode($before[$f] ?? null), "CO4: {$f} changed");
    }
    expect(coCall($this->w->colleague, 'GET', "/api/v1/correspondence/{$this->id}")->status())->toBe(404);
    expect(coCall($this->w->employee, 'POST', "/api/v1/correspondence/{$this->id}/comments", ['body' => 'Working on it'])->status())->toBeIn([200, 201], 'CO4: the assignee cannot comment');
});

it('CORR (Q-CO1): IN / OUT numbers are sequential and gapless per year and direction; a refused registration takes none; unique in the database', function () {
    [, $in2] = coRegister($this->w->hr);
    [, $out1] = coRegister($this->w->hr, ['direction' => 'outgoing']);
    expect(coCall($this->w->hr, 'POST', '/api/v1/correspondence', ['direction' => 'incoming', 'letter_date' => 'bad', 'counterparty' => 'X', 'subject' => 'X', 'is_confidential' => false])->status())->toBe(422);
    [, $in3] = coRegister($this->w->hr);
    $first = (string) DB::table('correspondence')->where('id', $this->id)->value('number');
    expect([$first, $in2, $in3, $out1])->toBe(['IN-2026-0001', 'IN-2026-0002', 'IN-2026-0003', 'OUT-2026-0001'], 'Q-CO1: numbering is not gapless per direction');

    DB::beginTransaction();
    try {
        $row = (array) DB::table('correspondence')->where('id', $this->id)->first();
        $row['id'] = (string) str()->uuid7();
        DB::table('correspondence')->insert($row);
        $duplicate = true;
    } catch (Throwable) {
        $duplicate = false;
    } finally {
        DB::rollBack();
    }
    expect($duplicate)->toBeFalse('Q-CO1: the database accepts a duplicate number');

    $this->travelTo('2027-01-04 10:00:00');
    [, $next] = coRegister($this->w->hr);
    expect($next)->toBe('IN-2027-0001', 'Q-CO1: the numbering does not restart with the year');
});

it('CORR: never deleted (no DELETE route; the database refuses a delete); the system admin reads no subject or summary in the audit log', function () {
    expect(coCall($this->w->hr, 'DELETE', "/api/v1/correspondence/{$this->id}")->status())->toBeIn([404, 405]);
    DB::beginTransaction();
    try {
        DB::table('correspondence')->where('id', $this->id)->delete();
        $deleted = true;
    } catch (Throwable) {
        $deleted = false;
    } finally {
        DB::rollBack();
    }
    expect($deleted)->toBeFalse('CORR: the database allows deleting a letter');

    coAs($this->w->sysadmin);
    $body = (string) test()->getJson('/api/v1/audit-logs?per_page=100')->assertOk()->getContent();
    expect(str_contains($body, 'COAUDITSUBJ') || str_contains($body, 'COAUDITSUMMARY'))->toBeFalse('CORR: the system admin reads a letter\'s subject or summary');
    coAs($this->w->hr);
    expect(str_contains((string) test()->getJson('/api/v1/audit-logs?per_page=100')->getContent(), 'COAUDITSUBJ'))->toBeTrue('CORR: the registration is not audited');
});

it('CORR (decided): a CONFIDENTIAL letter\'s audit rows keep no content, so even HR (a concerned HR member included) learns nothing', function () {
    [$conf] = coRegister($this->w->hr, ['is_confidential' => true, 'subject' => 'COCONFSUBJ', 'summary' => 'COCONFSUM', 'counterparty' => 'COCONFPARTY', 'external_reference' => 'COCONFREF', 'concerns' => [$this->w->admin->employee_id]]);
    expect(DB::table('audit_logs')->where('subject_id', $conf)->exists())->toBeTrue('CORR: the confidential registration is not audited');
    foreach (['hr' => $this->w->hr, 'admin (concerned HR)' => $this->w->admin] as $who => $u) {
        coAs($u);
        $body = (string) test()->getJson('/api/v1/audit-logs?per_page=100')->assertOk()->getContent();
        foreach (['COCONFSUBJ', 'COCONFSUM', 'COCONFPARTY', 'COCONFREF'] as $needle) {
            expect(str_contains($body, $needle))->toBeFalse("CORR: {$who} reads {$needle} of a confidential letter in the audit log");
        }
    }
    expect(str_contains((string) json_encode(DB::table('audit_logs')->where('subject_id', $conf)->get()->all()), 'COCONF'))->toBeFalse('CORR: confidential content is stored in audit values');
});
