<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (the decisions CO1, CO2, C4 + §8, FULL tier, security review, 2026-11-23). Target: tests/Security/Correspondence/.
 * Written from the plan only (not from the implementation). Picks: CorrespondenceSupport.php.
 * - CO1: `correspondence.manage` is new, SENSITIVE, HR's by default; registering, editing and assigning need it;
 * - CO2: a letter is seen by HR, the CEO, the Deputy and its assignees; everyone else gets 404 (the same as an unknown
 * id) and never finds it in the list or the `q` search;
 * - C4: a CONFIDENTIAL letter is never seen by a person it concerns, even one holding HR / CEO / Deputy (404, not
 * listed, not found by search);
 * - unassigning removes the access at once.
 * Tagged: fails today (no correspondence).
 */

use Illuminate\Support\Facades\DB;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;

require_once __DIR__.'/CorrespondenceSupport.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-23 10:00:00');
    $this->w = coWorld();
});

it('CORR (CO1): correspondence.manage is sensitive and HR\'s only; nobody else registers, edits or assigns', function () {
    expect(Permission::SENSITIVE)->toContain('correspondence.manage');
    $holders = DB::table('role_has_permissions')->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
        ->join('roles', 'roles.id', '=', 'role_has_permissions.role_id')->where('permissions.name', 'correspondence.manage')->pluck('roles.name')->sort()->values()->all();
    expect($holders)->toBe([Role::Hr->value], 'CO1: correspondence.manage is held by '.json_encode($holders));

    [$id] = coRegister($this->w->hr);
    coAssign($this->w->hr, $id, [$this->w->employee])->assertOk();
    $fail = [];
    foreach (['ceo', 'deputy', 'employee', 'itManager', 'sysadmin'] as $who) {
        $u = $this->w->{$who};
        foreach ([
            'register' => coCall($u, 'POST', '/api/v1/correspondence', ['direction' => 'incoming', 'letter_date' => '2026-11-20', 'counterparty' => 'X', 'subject' => 'X', 'is_confidential' => false])->status(),
            'edit' => coCall($u, 'PATCH', "/api/v1/correspondence/{$id}", ['subject' => 'changed'])->status(),
            'assign' => coAssign($u, $id, [$u])->status(),
        ] as $what => $status) {
            if (! in_array($status, [403, 404], true)) {
                $fail[] = "{$who} {$what}: {$status}";
            }
        }
    }
    expect($fail)->toBe([], "CO1:\n".implode("\n", $fail));
});

it('CORR (CO2): HR, the CEO, the Deputy and the assignees see a letter; everyone else 404, not listed, not found by q', function () {
    [$id] = coRegister($this->w->hr, ['subject' => 'COFINDME عقد توريد']);
    coAssign($this->w->hr, $id, [$this->w->employee])->assertOk();
    $unknown = (string) str()->uuid7();
    $fail = [];
    foreach (['hr' => true, 'admin' => true, 'ceo' => true, 'deputy' => true, 'employee' => true, 'colleague' => false, 'itManager' => false, 'opsWorker' => false, 'sysadmin' => false] as $who => $sees) {
        $u = $this->w->{$who};
        $show = coCall($u, 'GET', "/api/v1/correspondence/{$id}")->status();
        if ($show !== ($sees ? 200 : 404)) {
            $fail[] = "{$who} show: {$show}";
        }
        if (! $sees && coCall($u, 'GET', "/api/v1/correspondence/{$unknown}")->status() !== 404) {
            $fail[] = "{$who}: an unknown id does not answer 404 the same way";
        }
        foreach ([[], ['q' => 'COFINDME']] as $q) {
            if (in_array($id, coList($u, $q), true) !== $sees) {
                $fail[] = "{$who} list ".json_encode($q).': '.($sees ? 'missing' : 'LISTED');
            }
        }
    }
    expect($fail)->toBe([], "CO2:\n".implode("\n", $fail));
});

it('CORR (C4): a confidential letter is never seen by a person it concerns, even holding HR, CEO or Deputy', function () {
    [$id] = coRegister($this->w->hr, ['is_confidential' => true, 'subject' => 'COCONCERN إنذار قانوني', 'concerns' => [$this->w->admin->employee_id, $this->w->deputy->employee_id]]);
    coAssign($this->w->hr, $id, [$this->w->employee])->assertOk();
    $fail = [];
    foreach (['admin (HR, concerned)' => $this->w->admin, 'deputy (concerned)' => $this->w->deputy] as $who => $u) {
        if (coCall($u, 'GET', "/api/v1/correspondence/{$id}")->status() !== 404) {
            $fail[] = "{$who} opens it";
        }
        foreach ([[], ['q' => 'COCONCERN']] as $q) {
            if (in_array($id, coList($u, $q), true)) {
                $fail[] = "{$who} lists it ".json_encode($q);
            }
        }
    }
    foreach (['hr', 'ceo', 'employee'] as $who) {
        if (coCall($this->w->{$who}, 'GET', "/api/v1/correspondence/{$id}")->status() !== 200) {
            $fail[] = "{$who} (not concerned) cannot open it";
        }
    }
    // DECIDED: assigning a concerned person, or adding a concern that hits a current assignee → a GENERIC 422 (the
    // message names neither the person nor the concern); nothing changes.
    $r = coAssign($this->w->hr, $id, [$this->w->admin]);
    if ($r->status() !== 422 || str_contains((string) $r->getContent(), (string) $this->w->admin->employee->full_name_ar)) {
        $fail[] = 'assigning a concerned person: '.$r->status().' (expected a generic 422)';
    }
    if (DB::table('correspondence_assignees')->where('correspondence_id', $id)->where('user_id', $this->w->admin->id)->whereNull('removed_at')->exists()) {
        $fail[] = 'a concerned person became an assignee';
    }
    if (coCall($this->w->admin, 'GET', "/api/v1/correspondence/{$id}")->status() !== 404) {
        $fail[] = 'a concerned person sees it after the assign attempt';
    }
    $r = coCall($this->w->hr, 'PATCH', "/api/v1/correspondence/{$id}", ['concerns' => [$this->w->admin->employee_id, $this->w->deputy->employee_id, $this->w->employee->employee_id]]);
    if ($r->status() !== 422) {
        $fail[] = 'adding a concern that hits the current assignee: '.$r->status().' (expected 422)';
    }
    if (coCall($this->w->employee, 'GET', "/api/v1/correspondence/{$id}")->status() !== 200) {
        $fail[] = 'the refused concern change still cut the assignee off';
    }
    expect($fail)->toBe([], "C4:\n".implode("\n", $fail));
});

it('CORR (CO2): unassigning removes the access at once', function () {
    [$id] = coRegister($this->w->hr);
    coAssign($this->w->hr, $id, [$this->w->employee])->assertOk();
    expect(coCall($this->w->employee, 'GET', "/api/v1/correspondence/{$id}")->status())->toBe(200);
    coCall($this->w->hr, 'POST', "/api/v1/correspondence/{$id}/unassign", ['user_ids' => [$this->w->employee->id]])->assertOk();
    expect(coCall($this->w->employee, 'GET', "/api/v1/correspondence/{$id}")->status())->toBe(404, 'CO2: an unassigned person still opens the letter')
        ->and(in_array($id, coList($this->w->employee), true))->toBeFalse('CO2: an unassigned person still lists the letter')
        ->and(coCall($this->w->employee, 'POST', "/api/v1/correspondence/{$id}/status", ['status' => 'in_progress'])->status())->toBe(404);
});
