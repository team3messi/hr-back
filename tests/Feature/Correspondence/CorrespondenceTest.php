<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Models\User;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

require_once __DIR__.'/../../Security/Correspondence/CorrespondenceSupport.php';

/*
| Correspondence (PHASE_11_PLAN §0.5 CO1–CO7): the workflow details the auditor's specs leave to the builder:
| abilities, status mechanics, read-only closed letters, concerns, replies, filters, the reminder command.
*/

function ctNotices(User $u, string $kind): int
{
    return DB::table('notifications')->where('notifiable_id', $u->id)->where('data', 'like', '%'.$kind.'%')->count();
}

beforeEach(function () {
    $this->travelTo('2026-11-23 10:00:00'); // Monday
    $this->w = CoreWorld::build();
});

it('moves through the statuses with the right abilities, and keeps a closed letter read-only', function () {
    [$id, $number] = coRegister($this->w->hr, ['subject' => 'Supply contract']);
    expect($number)->toBe('IN-2026-0001');
    coCall($this->w->hr, 'GET', "/api/v1/correspondence/{$id}")->assertOk()
        ->assertJsonPath('data.status', 'registered')
        ->assertJsonPath('data.abilities', ['update' => true, 'assign' => true, 'set_status' => true, 'reopen' => false, 'comment' => true, 'attach' => true]);

    coAssign($this->w->hr, $id, [$this->w->employee, $this->w->colleague])->assertOk()->assertJsonPath('data.status', 'assigned')->assertJsonCount(2, 'data.assignees');
    coCall($this->w->hr, 'POST', "/api/v1/correspondence/{$id}/unassign", ['user_ids' => [$this->w->colleague->id]])->assertOk()->assertJsonPath('data.status', 'assigned');
    coCall($this->w->hr, 'POST', "/api/v1/correspondence/{$id}/unassign", ['user_ids' => [$this->w->employee->id]])->assertOk()->assertJsonPath('data.status', 'registered');
    coAssign($this->w->hr, $id, [$this->w->employee])->assertOk();
    expect(ctNotices($this->w->employee, 'correspondence_assigned'))->toBe(2);

    coCall($this->w->employee, 'GET', "/api/v1/correspondence/{$id}")->assertOk()
        ->assertJsonPath('data.abilities', ['update' => false, 'assign' => false, 'set_status' => true, 'reopen' => false, 'comment' => true, 'attach' => true])
        ->assertJsonMissingPath('data.concerns');
    coCall($this->w->ceo, 'GET', "/api/v1/correspondence/{$id}")->assertOk()->assertJsonPath('data.abilities.set_status', false);
    coCall($this->w->ceo, 'POST', "/api/v1/correspondence/{$id}/comments", ['body' => 'x'])->assertForbidden();
    coCall($this->w->ceo, 'POST', "/api/v1/correspondence/{$id}/status", ['status' => 'closed'])->assertForbidden();

    coCall($this->w->employee, 'POST', "/api/v1/correspondence/{$id}/status", ['status' => 'assigned'])->assertUnprocessable();
    coCall($this->w->employee, 'POST', "/api/v1/correspondence/{$id}/comments", ['body' => 'On it'])->assertCreated()->assertJsonPath('data.body', 'On it');
    coCall($this->w->employee, 'POST', "/api/v1/correspondence/{$id}/status", ['status' => 'closed'])->assertOk()->assertJsonPath('data.status', 'closed');
    coCall($this->w->employee, 'POST', "/api/v1/correspondence/{$id}/status", ['status' => 'in_progress'])->assertForbidden();

    coCall($this->w->hr, 'PATCH', "/api/v1/correspondence/{$id}", ['subject' => 'changed'])->assertUnprocessable();
    coAssign($this->w->hr, $id, [$this->w->colleague])->assertUnprocessable();
    coCall($this->w->hr, 'GET', "/api/v1/correspondence/{$id}")->assertOk()->assertJsonPath('data.abilities.reopen', true)->assertJsonPath('data.abilities.update', false);
    coCall($this->w->hr, 'POST', "/api/v1/correspondence/{$id}/status", ['status' => 'in_progress'])->assertOk()->assertJsonPath('data.closed_at', null);
    coCall($this->w->hr, 'PATCH', "/api/v1/correspondence/{$id}", ['subject' => 'Supply contract (amended)', 'due_on' => '2026-12-01'])->assertOk()
        ->assertJsonPath('data.subject', 'Supply contract (amended)');

    expect(DB::table('correspondence_status_events')->where('correspondence_id', $id)->orderBy('occurred_at')->pluck('to_status')->all())
        ->toBe(['registered', 'assigned', 'registered', 'assigned', 'closed', 'in_progress'])
        ->and(DB::table('audit_logs')->where('subject_id', $id)->pluck('action')->unique()->sort()->values()->all())
        ->toBe(['correspondence.assigned', 'correspondence.comment_added', 'correspondence.registered', 'correspondence.reopened', 'correspondence.status_changed', 'correspondence.unassigned', 'updated']);
});

it('keeps concerns growing only, refuses a concerned assignee generically, and validates replies', function () {
    [$id] = coRegister($this->w->hr, ['is_confidential' => true, 'concerns' => [$this->w->colleague->employee_id]]);
    coAssign($this->w->hr, $id, [$this->w->colleague])->assertUnprocessable()->assertJsonValidationErrors('user_ids');
    coAssign($this->w->hr, $id, [$this->w->sysadmin])->assertUnprocessable();
    coAssign($this->w->hr, $id, [$this->w->employee])->assertOk();
    coCall($this->w->hr, 'PATCH', "/api/v1/correspondence/{$id}", ['concerns' => []])->assertUnprocessable()->assertJsonValidationErrors('concerns');
    coCall($this->w->hr, 'PATCH', "/api/v1/correspondence/{$id}", ['concerns' => [$this->w->colleague->employee_id, $this->w->employee->employee_id]])
        ->assertUnprocessable()->assertJsonValidationErrors('concerns');
    coCall($this->w->hr, 'GET', "/api/v1/correspondence/{$id}")->assertOk()->assertJsonCount(1, 'data.concerns');

    // A non-confidential letter may concern an assignee; turning it confidential then is refused.
    [$open] = coRegister($this->w->hr, ['concerns' => [$this->w->opsWorker->employee_id]]);
    coAssign($this->w->hr, $open, [$this->w->opsWorker])->assertOk();
    coCall($this->w->hr, 'PATCH', "/api/v1/correspondence/{$open}", ['is_confidential' => true])->assertUnprocessable();

    // CO5: only an outgoing letter answers an incoming one.
    [$out] = coRegister($this->w->hr, ['direction' => 'outgoing']);
    coCall($this->w->hr, 'POST', '/api/v1/correspondence', ['direction' => 'incoming', 'letter_date' => '2026-11-20', 'counterparty' => 'X', 'subject' => 'X', 'is_confidential' => false, 'in_reply_to_id' => $open])
        ->assertUnprocessable()->assertJsonValidationErrors('in_reply_to_id');
    coCall($this->w->hr, 'POST', '/api/v1/correspondence', ['direction' => 'outgoing', 'letter_date' => '2026-11-20', 'counterparty' => 'X', 'subject' => 'X', 'is_confidential' => false, 'in_reply_to_id' => $out])
        ->assertUnprocessable()->assertJsonValidationErrors('in_reply_to_id');
    // HR sets the answered letter on an existing outgoing one.
    coCall($this->w->admin, 'PATCH', "/api/v1/correspondence/{$out}", ['in_reply_to_id' => $open])->assertOk()->assertJsonPath('data.in_reply_to.id', $open);
});

it('filters the register inside the scope only', function () {
    [$a] = coRegister($this->w->hr, ['subject' => 'Tender ALPHA', 'due_on' => '2026-11-20']);
    [$b] = coRegister($this->w->hr, ['direction' => 'outgoing', 'external_reference' => 'REF-77']);
    coAssign($this->w->hr, $b, [$this->w->employee])->assertOk();

    expect(coList($this->w->hr, ['overdue' => 1]))->toBe([$a])
        ->and(coList($this->w->hr, ['direction' => 'outgoing']))->toBe([$b])
        ->and(coList($this->w->hr, ['q' => 'ref-77']))->toBe([$b])
        ->and(coList($this->w->hr, ['year' => 2025]))->toBe([])
        ->and(coList($this->w->employee))->toBe([$b])
        ->and(coList($this->w->employee, ['q' => 'ALPHA']))->toBe([])
        ->and(coList($this->w->employee, ['assigned' => 'me']))->toBe([$b])
        ->and(coList($this->w->sysadmin))->toBe([]);
    coCall($this->w->hr, 'GET', '/api/v1/correspondence?status=bogus')->assertUnprocessable();
});

it('reminds the assignees once, the working day before, and tells HR daily of overdue letters', function () {
    [$id] = coRegister($this->w->hr, ['subject' => 'Due tomorrow', 'due_on' => '2026-11-24']);
    coAssign($this->w->hr, $id, [$this->w->employee])->assertOk();

    Artisan::call('correspondence:remind');
    Artisan::call('correspondence:remind');
    expect(ctNotices($this->w->employee, 'correspondence_due_soon'))->toBe(1)
        ->and(ctNotices($this->w->hr, 'correspondence_overdue'))->toBe(0);

    $this->travelTo('2026-11-25 09:00:00');
    Artisan::call('correspondence:remind');
    Artisan::call('correspondence:remind');
    $this->travelTo('2026-11-26 09:00:00');
    Artisan::call('correspondence:remind');
    expect(ctNotices($this->w->hr, 'correspondence_overdue'))->toBe(2)
        ->and(ctNotices($this->w->employee, 'correspondence_overdue'))->toBe(0);

    coCall($this->w->employee, 'POST', "/api/v1/correspondence/{$id}/status", ['status' => 'closed'])->assertOk();
    $this->travelTo('2026-11-29 09:00:00');
    Artisan::call('correspondence:remind');
    expect(ctNotices($this->w->hr, 'correspondence_overdue'))->toBe(2);
});
