<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (the decisions REC-R1, REC-R2, REC-R3 + §6 tests, FULL tier, security review, 2026-11-23). Target: tests/Security/Recruitment/.
 * Written from the plan only (not from the implementation). Picks: RecruitmentSupport.php.
 * - `recruitment.manage` is new, SENSITIVE, HR's only; HR creates, edits and moves stages (REC-R2), interview included;
 * - REC-R1: the EXACT hiring department's head sees that department's candidates (a parent head, another head: 404), in the
 * list, the search and the filters; it never changes the stage or the department;
 * - REC-R3: interview notes are read and added by HR and that head; general notes are HR's only (the head never sees them);
 * - everyone else (employee, CEO, Deputy, system admin, storekeeper): 404 on a candidate (same as unknown), no list.
 * Tagged: fails today (no recruitment).
 */

use Illuminate\Support\Facades\DB;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;

require_once __DIR__.'/RecruitmentSupport.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-23 10:00:00');
    $this->w = rcWorld();
    $this->itCand = rcCandidate($this->w->hr, $this->w->it->id, ['full_name' => 'RCFINDME مرشح البرمجة']);
    $this->opsCand = rcCandidate($this->w->hr, $this->w->ops->id);
});

it('RECRUIT: recruitment.manage is sensitive and HR\'s only; nobody else creates or edits candidates', function () {
    expect(Permission::SENSITIVE)->toContain('recruitment.manage');
    $holders = DB::table('role_has_permissions')->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
        ->join('roles', 'roles.id', '=', 'role_has_permissions.role_id')->where('permissions.name', 'recruitment.manage')->pluck('roles.name')->all();
    expect($holders)->toBe([Role::Hr->value]);
    foreach (['itManager', 'ceo', 'deputy', 'employee', 'sysadmin'] as $who) {
        expect(rcCall($this->w->{$who}, 'POST', '/api/v1/candidates', ['full_name' => 'X', 'department_id' => $this->w->it->id, 'source' => 'other'])->status())
            ->toBe(403, "RECRUIT: {$who} created a candidate");
    }
});

it('RECRUIT (REC-R1): only the exact hiring department\'s head sees its candidates (list, q search, filters); others 404, like unknown', function () {
    $unknown = (string) str()->uuid7();
    $fail = [];
    foreach (['hr' => true, 'admin' => true, 'itManager' => true, 'gmManager' => false, 'ceo' => false, 'deputy' => false, 'employee' => false, 'sysadmin' => false] as $who => $sees) {
        $u = $this->w->{$who};
        if (($s = rcCall($u, 'GET', "/api/v1/candidates/{$this->itCand}")->status()) !== ($sees ? 200 : 404)) {
            $fail[] = "{$who} show: {$s}";
        }
        if (! $sees && rcCall($u, 'GET', "/api/v1/candidates/{$unknown}")->status() !== 404) {
            $fail[] = "{$who}: an unknown id does not answer 404";
        }
        foreach ([[], ['q' => 'RCFINDME'], ['department_id' => $this->w->it->id]] as $q) {
            if (in_array($this->itCand, rcList($u, $q), true) !== $sees) {
                $fail[] = "{$who} list ".json_encode($q).': '.($sees ? 'missing' : 'LISTED');
            }
        }
    }
    foreach ([[], ['department_id' => $this->w->ops->id], ['q' => 'مرشح']] as $q) {
        if (in_array($this->opsCand, rcList($this->w->itManager, $q), true)) {
            $fail[] = 'the IT head lists an OPS candidate with '.json_encode($q);
        }
    }
    expect($fail)->toBe([], "R1:\n".implode("\n", $fail));
});

it('RECRUIT (REC-R2): the head never changes the stage (interview included) or the department; HR does', function () {
    foreach (['interview' => ['interview_at' => '2026-11-26 10:00'], 'accepted' => [], 'rejected' => ['rejection_reason' => 'other']] as $stage => $extra) {
        expect(rcStage($this->w->itManager, $this->itCand, $stage, $extra)->status())->toBe(403, "R2: the head moved a candidate to {$stage}");
    }
    rcCall($this->w->itManager, 'PATCH', "/api/v1/candidates/{$this->itCand}", ['department_id' => $this->w->ops->id, 'full_name' => 'changed']);
    $row = DB::table('candidates')->where('id', $this->itCand)->first();
    expect([$row->stage, $row->department_id])->toBe(['new', $this->w->it->id], 'R2: the head changed the stage or the department');
    expect(rcStage($this->w->hr, $this->itCand, 'interview', ['interview_at' => '2026-11-26 10:00'])->status())->toBe(200, 'R2: HR cannot schedule the interview');
});

it('RECRUIT (REC-R3): interview notes for HR and that head; general notes are HR\'s only', function () {
    rcNote($this->w->hr, $this->itCand, 'general', 'RCGENERAL hr only')->assertCreated();
    expect(rcNote($this->w->itManager, $this->itCand, 'interview', 'RCINTERVIEW good')->status())->toBe(201, 'R3: the head cannot add an interview note');
    expect(rcNote($this->w->itManager, $this->itCand, 'general', 'RCHEADGENERAL')->status())->toBe(403, 'R3: the head added a general note');
    $forHead = (string) rcCall($this->w->itManager, 'GET', "/api/v1/candidates/{$this->itCand}/notes")->assertOk()->getContent()
        .rcCall($this->w->itManager, 'GET', "/api/v1/candidates/{$this->itCand}")->getContent();
    expect(str_contains($forHead, 'RCGENERAL'))->toBeFalse('R3: the head reads a general note')
        ->and(str_contains($forHead, 'RCINTERVIEW'))->toBeTrue();
    foreach (['gmManager', 'ceo', 'employee'] as $who) {
        expect(rcCall($this->w->{$who}, 'GET', "/api/v1/candidates/{$this->itCand}/notes")->status())->toBe(404, "R3: {$who} reads the notes");
        expect(rcNote($this->w->{$who}, $this->itCand, 'interview', 'x')->status())->toBe(404, "R3: {$who} added a note");
    }
});
