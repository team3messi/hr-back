<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifier;
use Modules\Requests\Models\AdministrativeNeed;
use Modules\Workflow\Models\Delegation;
use Modules\Workflow\Services\ApprovalEngine;

require_once __DIR__.'/../Requests/w3_needs_helpers.php';

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-11-19 10:00:00'); // Thursday; weekend = Friday
    $this->w = w3NeedsWorld();
    $this->w->employee->employee->update(['full_name_ar' => 'سارة علي', 'full_name_en' => 'Sara Ali']);
});

/** @return list<array<string, mixed>> the user's in-app notifications (data), oldest first */
function w3Inbox(User $user): array
{
    return $user->notifications()->reorder()->orderBy('created_at')->orderBy('id')->get()->map(fn ($n) => $n->data)->all();
}

/** @return list<string> */
function w3Kinds(User $user): array
{
    return array_column(w3Inbox($user), 'kind');
}

function w3Decide(User $as, AdministrativeNeed $need, string $action, array $body = []): void
{
    w3ActingAs($as);
    test()->postJson('/api/v1/approval-steps/'.w3PendingStep($need)->id.'/'.$action, $body)->assertOk();
}

it('tells the assigned manager, in their language, with the request type, requester and a link', function () {
    $this->w->manager->update(['locale' => 'en']);

    $need = w3SubmitNeed($this->w->employee);

    expect(w3Inbox($this->w->manager))->toHaveCount(1)
        ->and(w3Inbox($this->w->manager)[0])->toMatchArray([
            'kind' => 'approval.step_activated',
            'title' => 'Request awaiting your decision',
            'body' => 'The administrative need request of Sara Ali is waiting for your decision (Awaiting department manager).',
            'subject_type' => 'administrative_need',
            'subject_id' => $need->id,
            'url_path' => "/requests/administrative_need/{$need->id}",
        ])
        ->and(w3Kinds($this->w->employee))->toBe(['approval_progress.received'])
        ->and(w3Inbox($this->w->admin))->toBe([]);
});

it('writes Arabic for Arabic recipients', function () {
    w3SubmitNeed($this->w->employee);

    expect(w3Inbox($this->w->manager)[0]['body'])->toBe('طلب الاحتياج الإداري الخاص بـ سارة علي بانتظار قرارك (بانتظار رئيس القسم).');
});

it('also tells the manager\'s active delegate', function () {
    $delegate = w3InDepartment(w3User(), $this->w->ops);
    Delegation::query()->create([
        'delegator_employee_id' => $this->w->manager->employee_id, 'delegate_employee_id' => $delegate->employee_id,
        'starts_on' => '2026-11-19', 'ends_on' => '2026-11-25',
    ]);

    w3SubmitNeed($this->w->employee);

    expect(w3Kinds($delegate))->toBe(['approval.step_activated'])
        ->and(w3Kinds($this->w->manager))->toBe(['approval.step_activated']);
});

it('tells every eligible user of a role step, but not the requester or an earlier approver', function () {
    $secondAdmin = w3InDepartment(w3User(Role::Hr), $this->w->ops);
    $managerAndAdmin = $this->w->manager->assignRole('hr');
    $need = w3SubmitNeed($this->w->employee);

    w3Decide($managerAndAdmin, $need, 'approve');

    expect(w3Kinds($this->w->admin))->toBe(['approval.step_activated'])
        ->and(w3Kinds($secondAdmin))->toBe(['approval.step_activated'])
        ->and(w3Kinds($managerAndAdmin))->toBe(['approval.step_activated']) // only their own (manager) step, not the Administration step (E1)
        ->and(w3Kinds($this->w->employee))->toBe(['approval_progress.received', 'approval_progress.advanced'])
        ->and(w3Kinds($this->w->hr))->toBe(['approval.step_activated']) // Every HR holder is eligible
        ->and(w3Kinds($this->w->deputy))->toBe([]);
});

it('tells the requester when the need is completed, with Administration\'s note', function () {
    $need = w3SubmitNeed($this->w->employee);
    w3Decide($this->w->manager, $need, 'approve');
    w3Decide($this->w->admin, $need, 'approve', ['note' => 'سُلّمت المواد']);

    $last = collect(w3Inbox($this->w->employee))->last();

    expect(w3Kinds($this->w->employee))->toBe(['approval_progress.received', 'approval_progress.advanced', 'approval.completed'])
        ->and($last['title'])->toBe('تم إنجاز الطلب')
        ->and($last['body'])->toBe('تم إنجاز طلب الاحتياج الإداري الخاص بـ سارة علي. ملاحظة: سُلّمت المواد');
});

it('tells the requester and the manager who submitted on behalf about a rejection, with the reason', function () {
    $need = w3SubmitNeed($this->w->manager, ['employee_id' => $this->w->employee->employee_id]);
    $this->w->manager->update(['locale' => 'en']);

    w3Decide($this->w->admin, $need, 'reject', ['reason' => 'Not in budget']);

    expect(w3Kinds($this->w->employee))->toBe(['approval.submitted_on_behalf', 'approval.rejected']) // PDF §7-6
        ->and(collect(w3Inbox($this->w->manager))->last())->toMatchArray([
            'kind' => 'approval.rejected',
            'body' => 'The administrative need request of Sara Ali was rejected. Reason: Not in budget',
        ]);
});

it('tells the submitter and the waiting approvers, but not the requester who withdrew it', function () {
    $own = w3SubmitNeed($this->w->employee);
    $this->postJson("/api/v1/administrative-needs/{$own->id}/withdraw")->assertOk();

    expect(w3Kinds($this->w->employee))->toBe(['approval_progress.received']) // the receipt; never told about their own withdrawal
        ->and(w3Kinds($this->w->manager))->toBe(['approval.step_activated', 'approval.withdrawn']); // the waiting approver

    $onBehalf = w3SubmitNeed($this->w->manager, ['employee_id' => $this->w->employee->employee_id]);
    w3ActingAs($this->w->employee);
    $this->postJson("/api/v1/administrative-needs/{$onBehalf->id}/withdraw", ['reason' => 'لم يعد مطلوباً'])->assertOk();

    expect(w3Kinds($this->w->employee))->toBe(['approval_progress.received', 'approval.submitted_on_behalf']) // told at submission, not about their own withdrawal
        ->and(collect(w3Inbox($this->w->manager))->last())->toMatchArray([
            'kind' => 'approval.withdrawn',
            'body' => 'تم سحب طلب الاحتياج الإداري الخاص بـ سارة علي. السبب: لم يعد مطلوباً',
        ])
        ->and(w3Kinds($this->w->admin))->toBe(['approval.step_activated', 'approval.withdrawn']); // waiting at the Administration step
});

it('does not tell the approver who cancelled it themselves', function () {
    $need = w3SubmitNeed($this->w->employee);

    app(ApprovalEngine::class)->cancel(w3InstanceOf($need), $this->w->manager, 'خطأ');

    expect(w3Kinds($this->w->manager))->toBe(['approval.step_activated'])
        ->and(w3Kinds($this->w->employee))->toBe(['approval_progress.received', 'approval.cancelled']);
});

it('reminds the approver after 2 working days and escalates after 3 to HR: previous approver, requester and HR are told (V29)', function () {
    $need = w3SubmitNeed($this->w->employee);
    $step = w3PendingStep($need);
    $engine = app(ApprovalEngine::class);

    // Reminder due 2 working days later (Fri is the weekend): Sun 22 10:00; escalation: Mon 23 10:00.
    $this->travelTo('2026-11-22 10:30:00');
    expect($engine->remind($step->id))->toBeTrue()
        ->and(w3Kinds($this->w->manager))->toBe(['approval.step_activated', 'approval.step_reminded']);

    $this->travelTo('2026-11-23 10:30:00');
    expect($engine->escalate($step->id))->toBeTrue()
        ->and(w3Kinds($this->w->manager))->toBe(['approval.step_activated', 'approval.step_reminded', 'approval.escalated_from_you'])
        ->and(w3Kinds($this->w->employee))->toBe(['approval_progress.received', 'approval.escalated'])
        ->and(w3Kinds($this->w->topManager))->toBe([], 'V29: the manager above is never told (never an approver)')
        ->and(w3Kinds($this->w->admin))->toBe(['approval.step_activated']);

    expect(collect(w3Inbox($this->w->employee))->last()['body'])
        ->toBe('لم يُبتّ في طلب الاحتياج الإداري الخاص بـ سارة علي في الوقت المحدد فنُقل إلى المعتمد التالي (بانتظار رئيس القسم).');
});

it('sends the emails in each recipient\'s language too', function () {
    $this->w->manager->update(['locale' => 'en']);

    w3SubmitNeed($this->w->employee);

    $subjects = collect(app('mailer')->getSymfonyTransport()->messages())
        ->map(fn ($m) => [$m->getOriginalMessage()->getTo()[0]->getAddress(), $m->getOriginalMessage()->getSubject()])
        ->all();

    expect($subjects)->toContain([$this->w->manager->email, 'Request awaiting your decision']);
});

it('lists notifications created in the same second in the order they were sent', function () {
    $notifier = app(Notifier::class);

    foreach (range(1, 6) as $i) {
        $notifier->send([$this->w->employee], new NotificationMessage(
            kind: "test.{$i}", titleKey: 'notifications.open', bodyKey: 'notifications.open',
        ));
    }

    w3ActingAs($this->w->employee);
    $kinds = collect($this->getJson('/api/v1/notifications')->assertOk()->json('data'))->pluck('kind')->all();

    expect($kinds)->toBe(['test.6', 'test.5', 'test.4', 'test.3', 'test.2', 'test.1']);
});

it('tells the other HR member once: a department without a manager skips the manager step (V29)', function () {
    // hr is in OPS (no manager): the manager step is skipped; the HR step goes to the other HR member (admin).
    $need = w3SubmitNeed($this->w->hr);

    expect(w3Kinds($this->w->admin))->toBe(['approval.step_activated'])
        ->and(w3PendingStep($need)->assigned_role)->toBe('hr');
});

it('sends the requester a receipt once, naming the waiting step, never to the approver; not again after an escalation', function () {
    $need = w3SubmitNeed($this->w->employee);

    expect(w3Kinds($this->w->employee))->toBe(['approval_progress.received'])
        ->and(collect(w3Inbox($this->w->employee))->last()['url_path'])->toBe("/requests/administrative_need/{$need->id}")
        ->and(w3Kinds($this->w->manager))->not->toContain('approval_progress.received');

    $this->travelTo('2026-11-23 10:30:00');
    app(ApprovalEngine::class)->escalate(w3PendingStep($need)->id);

    expect(array_count_values(w3Kinds($this->w->employee))['approval_progress.received'])->toBe(1);
});

it('sends no receipt for an on-behalf submission (the employee is told by submitted_on_behalf; the submitter acted)', function () {
    w3SubmitNeed($this->w->manager, ['employee_id' => $this->w->employee->employee_id]);

    expect(w3Kinds($this->w->employee))->toBe(['approval.submitted_on_behalf'])
        ->and(w3Kinds($this->w->manager))->not->toContain('approval_progress.received');
});

it('tells the requester when an intermediate step is approved and the request moves on, never the approver who decided', function () {
    $need = w3SubmitNeed($this->w->employee);
    w3Decide($this->w->manager, $need, 'approve');

    $progress = collect(w3Inbox($this->w->employee))->firstWhere('kind', 'approval_progress.advanced');
    expect($progress)->not->toBeNull()
        ->and($progress['url_path'])->toBe("/requests/administrative_need/{$need->id}")
        ->and(w3Kinds($this->w->manager))->not->toContain('approval_progress.advanced');
});

it('sends no progress for the final approval (the completion notice covers it)', function () {
    $need = w3SubmitNeed($this->w->employee);
    w3Decide($this->w->manager, $need, 'approve');
    w3Decide($this->w->admin, $need, 'approve');

    expect(array_count_values(w3Kinds($this->w->employee))['approval_progress.advanced'])->toBe(1)
        ->and(w3Kinds($this->w->employee))->toContain('approval.completed');
});
