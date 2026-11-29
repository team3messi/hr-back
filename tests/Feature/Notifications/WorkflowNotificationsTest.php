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

require_once __DIR__.'/../Requests/needs_helpers.php';

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-11-19 10:00:00'); // Thursday; weekend = Friday
    $this->w = needsWorld();
    $this->w->employee->employee->update(['full_name_ar' => 'سارة علي', 'full_name_en' => 'Sara Ali']);
});

/** @return list<array<string, mixed>> the user's in-app notifications (data), oldest first */
function workflowInboxOf(User $user): array
{
    return $user->notifications()->reorder()->orderBy('created_at')->orderBy('id')->get()->map(fn ($n) => $n->data)->all();
}

/** @return list<string> */
function workflowNotificationKindsOf(User $user): array
{
    return array_column(workflowInboxOf($user), 'kind');
}

function decideNeedStep(User $as, AdministrativeNeed $need, string $action, array $body = []): void
{
    actingAsUser($as);
    test()->postJson('/api/v1/approval-steps/'.pendingNeedStep($need)->id.'/'.$action, $body)->assertOk();
}

it('tells the assigned manager, in their language, with the request type, requester and a link', function () {
    $this->w->manager->update(['locale' => 'en']);

    $need = submitNeed($this->w->employee);

    expect(workflowInboxOf($this->w->manager))->toHaveCount(1)
        ->and(workflowInboxOf($this->w->manager)[0])->toMatchArray([
            'kind' => 'approval.step_activated',
            'title' => 'Request awaiting your decision',
            'body' => 'The administrative need request of Sara Ali is waiting for your decision (Awaiting department manager).',
            'subject_type' => 'administrative_need',
            'subject_id' => $need->id,
            'url_path' => "/requests/administrative_need/{$need->id}",
        ])
        ->and(workflowNotificationKindsOf($this->w->employee))->toBe(['approval_progress.received'])
        ->and(workflowInboxOf($this->w->admin))->toBe([]);
});

it('writes Arabic for Arabic recipients', function () {
    submitNeed($this->w->employee);

    expect(workflowInboxOf($this->w->manager)[0]['body'])->toBe('طلب الاحتياج الإداري الخاص بـ سارة علي بانتظار قرارك (بانتظار رئيس القسم).');
});

it('also tells the manager\'s active delegate', function () {
    $delegate = moveUserToDepartment(userWithRoleList(), $this->w->ops);
    Delegation::query()->create([
        'delegator_employee_id' => $this->w->manager->employee_id, 'delegate_employee_id' => $delegate->employee_id,
        'starts_on' => '2026-11-19', 'ends_on' => '2026-11-25',
    ]);

    submitNeed($this->w->employee);

    expect(workflowNotificationKindsOf($delegate))->toBe(['approval.step_activated'])
        ->and(workflowNotificationKindsOf($this->w->manager))->toBe(['approval.step_activated']);
});

it('tells every eligible user of a role step, but not the requester or an earlier approver', function () {
    $secondAdmin = moveUserToDepartment(userWithRoleList(Role::Hr), $this->w->ops);
    $managerAndAdmin = $this->w->manager->assignRole('hr');
    $need = submitNeed($this->w->employee);

    decideNeedStep($managerAndAdmin, $need, 'approve');

    expect(workflowNotificationKindsOf($this->w->admin))->toBe(['approval.step_activated'])
        ->and(workflowNotificationKindsOf($secondAdmin))->toBe(['approval.step_activated'])
        ->and(workflowNotificationKindsOf($managerAndAdmin))->toBe(['approval.step_activated']) // only their own (manager) step, not the Administration step (E1)
        ->and(workflowNotificationKindsOf($this->w->employee))->toBe(['approval_progress.received', 'approval_progress.advanced'])
        ->and(workflowNotificationKindsOf($this->w->hr))->toBe(['approval.step_activated']) // Every HR holder is eligible
        ->and(workflowNotificationKindsOf($this->w->deputy))->toBe([]);
});

it('tells the requester when the need is completed, with Administration\'s note', function () {
    $need = submitNeed($this->w->employee);
    decideNeedStep($this->w->manager, $need, 'approve');
    decideNeedStep($this->w->admin, $need, 'approve', ['note' => 'سُلّمت المواد']);

    $last = collect(workflowInboxOf($this->w->employee))->last();

    expect(workflowNotificationKindsOf($this->w->employee))->toBe(['approval_progress.received', 'approval_progress.advanced', 'approval.completed'])
        ->and($last['title'])->toBe('تم إنجاز الطلب')
        ->and($last['body'])->toBe('تم إنجاز طلب الاحتياج الإداري الخاص بـ سارة علي. ملاحظة: سُلّمت المواد');
});

it('tells the requester and the manager who submitted on behalf about a rejection, with the reason', function () {
    $need = submitNeed($this->w->manager, ['employee_id' => $this->w->employee->employee_id]);
    $this->w->manager->update(['locale' => 'en']);

    decideNeedStep($this->w->admin, $need, 'reject', ['reason' => 'Not in budget']);

    expect(workflowNotificationKindsOf($this->w->employee))->toBe(['approval.submitted_on_behalf', 'approval.rejected']) // PDF §7-6
        ->and(collect(workflowInboxOf($this->w->manager))->last())->toMatchArray([
            'kind' => 'approval.rejected',
            'body' => 'The administrative need request of Sara Ali was rejected. Reason: Not in budget',
        ]);
});

it('tells the submitter and the waiting approvers, but not the requester who withdrew it', function () {
    $own = submitNeed($this->w->employee);
    $this->postJson("/api/v1/administrative-needs/{$own->id}/withdraw")->assertOk();

    expect(workflowNotificationKindsOf($this->w->employee))->toBe(['approval_progress.received']) // the receipt; never told about their own withdrawal
        ->and(workflowNotificationKindsOf($this->w->manager))->toBe(['approval.step_activated', 'approval.withdrawn']); // the waiting approver

    $onBehalf = submitNeed($this->w->manager, ['employee_id' => $this->w->employee->employee_id]);
    actingAsUser($this->w->employee);
    $this->postJson("/api/v1/administrative-needs/{$onBehalf->id}/withdraw", ['reason' => 'لم يعد مطلوباً'])->assertOk();

    expect(workflowNotificationKindsOf($this->w->employee))->toBe(['approval_progress.received', 'approval.submitted_on_behalf']) // told at submission, not about their own withdrawal
        ->and(collect(workflowInboxOf($this->w->manager))->last())->toMatchArray([
            'kind' => 'approval.withdrawn',
            'body' => 'تم سحب طلب الاحتياج الإداري الخاص بـ سارة علي. السبب: لم يعد مطلوباً',
        ])
        ->and(workflowNotificationKindsOf($this->w->admin))->toBe(['approval.step_activated', 'approval.withdrawn']); // waiting at the Administration step
});

it('does not tell the approver who cancelled it themselves', function () {
    $need = submitNeed($this->w->employee);

    app(ApprovalEngine::class)->cancel(approvalInstanceOfNeed($need), $this->w->manager, 'خطأ');

    expect(workflowNotificationKindsOf($this->w->manager))->toBe(['approval.step_activated'])
        ->and(workflowNotificationKindsOf($this->w->employee))->toBe(['approval_progress.received', 'approval.cancelled']);
});

it('reminds the approver after 2 working days and escalates after 3 to HR: previous approver, requester and HR are told (V29)', function () {
    $need = submitNeed($this->w->employee);
    $step = pendingNeedStep($need);
    $engine = app(ApprovalEngine::class);

    // Reminder due 2 working days later (Fri is the weekend): Sun 22 10:00; escalation: Mon 23 10:00.
    $this->travelTo('2026-11-22 10:30:00');
    expect($engine->remind($step->id))->toBeTrue()
        ->and(workflowNotificationKindsOf($this->w->manager))->toBe(['approval.step_activated', 'approval.step_reminded']);

    $this->travelTo('2026-11-23 10:30:00');
    expect($engine->escalate($step->id))->toBeTrue()
        ->and(workflowNotificationKindsOf($this->w->manager))->toBe(['approval.step_activated', 'approval.step_reminded', 'approval.escalated_from_you'])
        ->and(workflowNotificationKindsOf($this->w->employee))->toBe(['approval_progress.received', 'approval.escalated'])
        ->and(workflowNotificationKindsOf($this->w->topManager))->toBe([], 'V29: the manager above is never told (never an approver)')
        ->and(workflowNotificationKindsOf($this->w->admin))->toBe(['approval.step_activated']);

    expect(collect(workflowInboxOf($this->w->employee))->last()['body'])
        ->toBe('لم يُبتّ في طلب الاحتياج الإداري الخاص بـ سارة علي في الوقت المحدد فنُقل إلى المعتمد التالي (بانتظار رئيس القسم).');
});

it('sends the emails in each recipient\'s language too', function () {
    $this->w->manager->update(['locale' => 'en']);

    submitNeed($this->w->employee);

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

    actingAsUser($this->w->employee);
    $kinds = collect($this->getJson('/api/v1/notifications')->assertOk()->json('data'))->pluck('kind')->all();

    expect($kinds)->toBe(['test.6', 'test.5', 'test.4', 'test.3', 'test.2', 'test.1']);
});

it('tells the other HR member once: a department without a manager skips the manager step (V29)', function () {
    // An OPS employee (no manager): the manager step is skipped; the HR step goes to HR (each member told once).
    $need = submitNeed(moveUserToDepartment(userWithRoleList(), $this->w->ops));

    expect(workflowNotificationKindsOf($this->w->admin))->toBe(['approval.step_activated'])
        ->and(pendingNeedStep($need)->assigned_role)->toBe('hr');
});

it('V44: an HR member\'s own request is approved at once, so no other HR member is asked', function () {
    $need = submitNeed($this->w->hr);

    expect(workflowNotificationKindsOf($this->w->admin))->not->toContain('approval.step_activated')
        ->and(approvalInstanceOfNeed($need)->status->value)->toBe('approved');
});

it('sends the requester a receipt once, naming the waiting step, never to the approver; not again after an escalation', function () {
    $need = submitNeed($this->w->employee);

    expect(workflowNotificationKindsOf($this->w->employee))->toBe(['approval_progress.received'])
        ->and(collect(workflowInboxOf($this->w->employee))->last()['url_path'])->toBe("/requests/administrative_need/{$need->id}")
        ->and(workflowNotificationKindsOf($this->w->manager))->not->toContain('approval_progress.received');

    $this->travelTo('2026-11-23 10:30:00');
    app(ApprovalEngine::class)->escalate(pendingNeedStep($need)->id);

    expect(array_count_values(workflowNotificationKindsOf($this->w->employee))['approval_progress.received'])->toBe(1);
});

it('sends no receipt for an on-behalf submission (the employee is told by submitted_on_behalf; the submitter acted)', function () {
    submitNeed($this->w->manager, ['employee_id' => $this->w->employee->employee_id]);

    expect(workflowNotificationKindsOf($this->w->employee))->toBe(['approval.submitted_on_behalf'])
        ->and(workflowNotificationKindsOf($this->w->manager))->not->toContain('approval_progress.received');
});

it('tells the requester when an intermediate step is approved and the request moves on, never the approver who decided', function () {
    $need = submitNeed($this->w->employee);
    decideNeedStep($this->w->manager, $need, 'approve');

    $progress = collect(workflowInboxOf($this->w->employee))->firstWhere('kind', 'approval_progress.advanced');
    expect($progress)->not->toBeNull()
        ->and($progress['url_path'])->toBe("/requests/administrative_need/{$need->id}")
        ->and(workflowNotificationKindsOf($this->w->manager))->not->toContain('approval_progress.advanced');
});

it('sends no progress for the final approval (the completion notice covers it)', function () {
    $need = submitNeed($this->w->employee);
    decideNeedStep($this->w->manager, $need, 'approve');
    decideNeedStep($this->w->admin, $need, 'approve');

    expect(array_count_values(workflowNotificationKindsOf($this->w->employee))['approval_progress.advanced'])->toBe(1)
        ->and(workflowNotificationKindsOf($this->w->employee))->toContain('approval.completed');
});
