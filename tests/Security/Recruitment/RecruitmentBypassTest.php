<?php

declare(strict_types=1);

/*
 * BYPASS PROBES (recruitment FULL review, the developer; security review, 2026-11-23). Untagged probes that pass are guards.
 * (1) a head's search by phone or email never matches (no oracle on fields it cannot see), and its views carry no
 * phone, email or rejection note (the developer minimisation);
 * (2) a head that loses the department loses its candidates at once (list, show, notes);
 * (3) creating a candidate cannot set the stage, a conversion or a purge date (mass assignment);
 * (4) after a conversion no audit row holds the candidate's phone or email.
 */

use Illuminate\Support\Facades\DB;
use Modules\Organization\Models\JobTitle;

require_once __DIR__.'/RecruitmentSupport.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-23 10:00:00');
    $this->w = rcWorld();
    $this->cand = rcCandidate($this->w->hr, $this->w->it->id, ['full_name' => 'RCBYP مرشح', 'phone' => '07806660001', 'email' => 'zq81mail@example.test']);
});

it('PROBE (1): a head finds nothing by phone or email, and sees no phone, email or rejection note', function () {
    foreach (['07806660001', '0780666', 'zq81mail@example.test', 'zq81mail'] as $q) {
        expect(in_array($this->cand, rcList($this->w->itManager, ['q' => $q]), true))->toBeFalse("PROBE (1): the head finds the candidate by «{$q}»");
    }
    expect(in_array($this->cand, rcList($this->w->itManager, ['q' => 'RCBYP']), true))->toBeTrue('setup: name search does not work for the head');
    rcStage($this->w->hr, $this->cand, 'rejected', ['rejection_reason' => 'other', 'rejection_note' => 'RCBYPNOTE'])->assertOk();
    $body = (string) rcCall($this->w->itManager, 'GET', "/api/v1/candidates/{$this->cand}")->assertOk()->getContent()
        .rcCall($this->w->itManager, 'GET', '/api/v1/candidates?per_page=100')->getContent();
    foreach (['07806660001', 'zq81mail@example.test', 'RCBYPNOTE'] as $needle) {
        expect(str_contains($body, $needle))->toBeFalse("PROBE (1): the head reads {$needle}");
    }
});

it('PROBE (2): a head that loses the department loses its candidates at once', function () {
    expect(rcCall($this->w->itManager, 'GET', "/api/v1/candidates/{$this->cand}")->status())->toBe(200);
    $this->w->it->update(['manager_employee_id' => $this->w->colleague->employee_id]);
    expect(rcCall($this->w->itManager, 'GET', "/api/v1/candidates/{$this->cand}")->status())->toBe(404)
        ->and(rcCall($this->w->itManager, 'GET', "/api/v1/candidates/{$this->cand}/notes")->status())->toBe(404)
        ->and(rcList($this->w->itManager))->toBe([])
        ->and(rcCall($this->w->colleague, 'GET', "/api/v1/candidates/{$this->cand}")->status())->toBe(200, 'PROBE (2): the new head does not see the candidate');
});

it('PROBE (3): creating a candidate cannot set its stage, a conversion or a purge date', function () {
    $r = rcCall($this->w->hr, 'POST', '/api/v1/candidates', ['full_name' => 'RCMASS', 'department_id' => $this->w->it->id, 'source' => 'other',
        'stage' => 'accepted', 'converted_employee_id' => $this->w->employee->employee_id, 'purge_after' => '2020-01-01']);
    expect($r->status())->toBeIn([201, 422]);
    if ($r->status() === 201) {
        $row = DB::table('candidates')->where('id', $r->json('data.id'))->first();
        expect($row->stage)->toBe('new')->and($row->converted_employee_id)->toBeNull()
            ->and($row->purge_after ?? null)->not->toBe('2020-01-01');
    }
});

it('PROBE (4): after a conversion no audit row holds the candidate\'s phone or email', function () {
    rcStage($this->w->hr, $this->cand, 'interview', ['interview_at' => '2026-11-25 10:00'])->assertOk();
    rcStage($this->w->hr, $this->cand, 'accepted')->assertOk();
    rcCall($this->w->hr, 'POST', "/api/v1/candidates/{$this->cand}/convert", ['employee_number' => 'RC-BYP', 'hire_date' => '2026-12-01', 'employment_type' => 'permanent', 'gender' => 'male', 'job_title_id' => JobTitle::factory()->create()->id] /* the candidate has no job title to pre-fill */)->assertCreated();
    $candidateRows = DB::table('audit_logs')->where('subject_id', $this->cand)->get();
    $blob = (string) json_encode($candidateRows->all(), JSON_UNESCAPED_UNICODE);
    expect(str_contains($blob, '07806660001') || str_contains($blob, 'zq81mail@example.test') || str_contains($blob, 'RCBYP'))->toBeFalse('PROBE (4): a candidate audit row holds personal values');
});
