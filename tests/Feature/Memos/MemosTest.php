<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Testing\TestResponse;
use Modules\Clearance\Models\ClearanceItem;
use Modules\Leave\Actions\SubmitLeaveRequest;
use Modules\Leave\Enums\LeaveRequestStatus;
use Modules\Leave\Models\LeaveRequest;
use Modules\Leave\Models\LeaveType;
use Modules\Leave\Services\LeaveSpec;
use Modules\Memos\Models\Issue;
use Modules\Memos\Models\Memo;
use Modules\Workflow\Models\ApprovalInstanceStep;

require_once __DIR__.'/../Requests/needs_helpers.php';

beforeEach(function (): void {
    $this->travelTo('2026-12-01 09:00:00'); // Tuesday
    $this->w = needsWorld();
    $this->unpaid = LeaveType::query()->where('code', 'unpaid')->firstOrFail();
});

function submitMemo(array $payload): TestResponse
{
    return test()->postJson('/api/v1/memos', ['subject' => 'مطالعة', 'body' => 'نص المطالعة', ...$payload]);
}

function pendingMemoStep(string $memoId): ApprovalInstanceStep
{
    $memo = Memo::query()->findOrFail($memoId);

    return $memo->approvalInstance()->firstOrFail()->steps()->where('status', 'pending')->firstOrFail();
}

function approveMemoStep(string $memoId, stdClass $w): void
{
    actingAsUser($w->manager);
    test()->postJson('/api/v1/approval-steps/'.pendingMemoStep($memoId)->id.'/approve')->assertOk();
    actingAsUser($w->admin);
    test()->postJson('/api/v1/approval-steps/'.pendingMemoStep($memoId)->id.'/approve', ['note' => 'موافق'])->assertOk();
}

it('converts an approved leave memo into an APPROVED leave request', function (): void {
    actingAsUser($this->w->employee);
    $id = submitMemo(['type' => 'leave', 'leave_type_id' => $this->unpaid->id, 'starts_on' => '2026-12-07', 'ends_on' => '2026-12-08'])
        ->assertCreated()
        ->assertJsonPath('data.number', 'MM-2026-0001')
        ->assertJsonPath('data.status', 'pending')
        ->json('data.id');

    approveMemoStep($id, $this->w);

    $memo = Memo::query()->findOrFail($id);
    $leave = LeaveRequest::query()->findOrFail($memo->converted_leave_request_id);
    expect($memo->status->value)->toBe('converted')
        ->and($leave->status)->toBe(LeaveRequestStatus::Approved)
        ->and($leave->employee_id)->toBe($this->w->employee->employee_id);
});

it('rolls the final approval back when the leave cannot be recorded (overlap)', function (): void {
    actingAsUser($this->w->employee);
    $id = submitMemo(['type' => 'leave', 'leave_type_id' => $this->unpaid->id, 'starts_on' => '2026-12-07'])->assertCreated()->json('data.id');
    actingAsUser($this->w->manager);
    $this->postJson('/api/v1/approval-steps/'.pendingMemoStep($id)->id.'/approve')->assertOk();
    // Meanwhile HR records another leave on the same day.
    app(SubmitLeaveRequest::class)->handle($this->w->hr, $this->w->employee->employee, $this->unpaid, new LeaveSpec(CarbonImmutable::parse('2026-12-07')), null, [], recordApproved: true);
    actingAsUser($this->w->admin);
    $this->postJson('/api/v1/approval-steps/'.pendingMemoStep($id)->id.'/approve')->assertUnprocessable();

    expect(Memo::query()->findOrFail($id)->status->value)->toBe('pending')
        ->and(pendingMemoStep($id)->status->value)->toBe('pending')
        ->and(LeaveRequest::query()->where('employee_id', $this->w->employee->employee_id)->count())->toBe(1);
});

it('converts a problem memo into an open issue the reporter and manager can follow', function (): void {
    actingAsUser($this->w->employee);
    $id = submitMemo(['type' => 'problem', 'subject' => 'تعطل التكييف'])->assertCreated()->json('data.id');
    approveMemoStep($id, $this->w);

    $issue = Issue::query()->findOrFail(Memo::query()->findOrFail($id)->converted_issue_id);
    expect($issue->number)->toBe('IS-2026-0001')->and($issue->status->value)->toBe('open');

    foreach ([$this->w->employee, $this->w->manager, $this->w->admin] as $viewer) {
        actingAsUser($viewer);
        $this->getJson("/api/v1/issues/{$issue->id}")->assertOk()->assertJsonCount(1, 'data.history');
    }

    actingAsUser($this->w->colleague);
    $this->getJson("/api/v1/issues/{$issue->id}")->assertNotFound(); // M-1 / A.18: a hidden record answers 404
    $this->getJson('/api/v1/issues')->assertOk()->assertJsonCount(0, 'data');
});

it('moves an issue through its status flow (issues.manage only), notifying the reporter', function (): void {
    actingAsUser($this->w->employee);
    $id = submitMemo(['type' => 'problem'])->assertCreated()->json('data.id');
    approveMemoStep($id, $this->w);
    $issueId = Memo::query()->findOrFail($id)->converted_issue_id;

    actingAsUser($this->w->manager);
    $this->postJson("/api/v1/issues/{$issueId}/status", ['status' => 'in_progress'])->assertForbidden();
    actingAsUser($this->w->deputy);
    $this->postJson("/api/v1/issues/{$issueId}/status", ['status' => 'in_progress'])->assertNotFound(); // A.18: hidden from the Deputy

    actingAsUser($this->w->admin);
    $this->postJson("/api/v1/issues/{$issueId}/status", ['status' => 'in_progress'])->assertOk();
    $this->postJson("/api/v1/issues/{$issueId}/status", ['status' => 'open'])->assertUnprocessable()->assertJsonValidationErrors('status');
    $this->postJson("/api/v1/issues/{$issueId}/status", ['status' => 'closed'])->assertUnprocessable()->assertJsonValidationErrors('note');
    $this->postJson("/api/v1/issues/{$issueId}/status", ['status' => 'resolved', 'note' => 'تم الإصلاح'])
        ->assertOk()->assertJsonPath('data.status', 'resolved')->assertJsonCount(3, 'data.history');
    $this->postJson("/api/v1/issues/{$issueId}/status", ['status' => 'closed', 'note' => 'x'])->assertUnprocessable();

    expect(DatabaseNotification::query()->where('type', 'issue.status_changed')->where('notifiable_id', $this->w->employee->id)->count())->toBe(2)
        ->and(DatabaseNotification::query()->where('type', 'issue.status_changed')->where('notifiable_id', $this->w->manager->id)->count())->toBe(2);
});

it('marks a rejected memo rejected and a withdrawn memo cancelled', function (): void {
    actingAsUser($this->w->employee);
    $rejected = submitMemo(['type' => 'problem'])->json('data.id');
    $withdrawn = submitMemo(['type' => 'problem'])->json('data.id');

    actingAsUser($this->w->manager);
    $this->postJson('/api/v1/approval-steps/'.pendingMemoStep($rejected)->id.'/reject', ['reason' => 'غير واضح'])->assertOk();
    actingAsUser($this->w->colleague);
    $this->postJson("/api/v1/memos/{$withdrawn}/withdraw")->assertNotFound(); // A.18 / RA-2: hidden from the colleague
    actingAsUser($this->w->employee);
    $this->postJson("/api/v1/memos/{$withdrawn}/withdraw")->assertOk()->assertJsonPath('data.status', 'cancelled');
    $this->postJson("/api/v1/memos/{$rejected}/withdraw")->assertUnprocessable();

    expect(Memo::query()->findOrFail($rejected)->status->value)->toBe('rejected');
});

it('lets a manager submit on behalf of their staff only', function (): void {
    actingAsUser($this->w->manager);
    submitMemo(['type' => 'problem', 'employee_id' => $this->w->employee->employee_id])->assertCreated()
        ->assertJsonPath('data.employee.id', $this->w->employee->employee_id);
    submitMemo(['type' => 'problem', 'employee_id' => $this->w->hr->employee_id])->assertForbidden();
    actingAsUser($this->w->colleague);
    submitMemo(['type' => 'problem', 'employee_id' => $this->w->employee->employee_id])->assertForbidden();
});

it('validates leave memos and scopes the memo list', function (): void {
    actingAsUser($this->w->employee);
    submitMemo(['type' => 'leave'])->assertUnprocessable()->assertJsonValidationErrors(['leave_type_id', 'starts_on']);
    $id = submitMemo(['type' => 'problem'])->assertCreated()->json('data.id');

    actingAsUser($this->w->colleague);
    $this->getJson("/api/v1/memos/{$id}")->assertNotFound(); // M-1 / A.18: a hidden record answers 404
    $this->getJson('/api/v1/memos')->assertOk()->assertJsonCount(0, 'data');
    foreach ([$this->w->manager, $this->w->topManager, $this->w->hr, $this->w->admin] as $viewer) {
        actingAsUser($viewer);
        $this->getJson('/api/v1/memos')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/memos/{$id}")->assertOk();
    }
});

it('filters memos by employee within what the viewer may see', function (): void {
    actingAsUser($this->w->employee);
    submitMemo(['type' => 'problem'])->assertCreated();
    actingAsUser($this->w->colleague);
    submitMemo(['type' => 'problem'])->assertCreated();

    foreach ([$this->w->hr, $this->w->manager] as $viewer) {
        actingAsUser($viewer);
        $this->getJson('/api/v1/memos?employee_id='.$this->w->employee->employee_id)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.employee.id', $this->w->employee->employee_id);
    }

    actingAsUser($this->w->colleague); // the filter never widens visibility
    $this->getJson('/api/v1/memos?employee_id='.$this->w->employee->employee_id)->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/memos?employee_id=nope')->assertUnprocessable();
});

it('refuses a leave memo for medical leave or leave needing a document (E5), at submission and at conversion', function (): void {
    $sick = LeaveType::query()->where('code', 'sick')->firstOrFail(); // a document is required over 1 day
    actingAsUser($this->w->employee);
    submitMemo(['type' => 'leave', 'leave_type_id' => $sick->id, 'starts_on' => '2026-12-07', 'ends_on' => '2026-12-08'])
        ->assertUnprocessable()->assertJsonValidationErrors('leave_type_id');

    // Medical (restricted) leave never goes through a memo, whatever its length (its text and files reach the manager).
    submitMemo(['type' => 'leave', 'leave_type_id' => $sick->id, 'starts_on' => '2026-12-07'])->assertUnprocessable()->assertJsonValidationErrors('leave_type_id');

    // A non-medical type that starts requiring a document before the final approval: the conversion still refuses.
    $id = submitMemo(['type' => 'leave', 'leave_type_id' => $this->unpaid->id, 'starts_on' => '2026-12-07'])->assertCreated()->json('data.id');
    $this->unpaid->update(['attachment_required_over' => 0]);
    actingAsUser($this->w->manager);
    $this->postJson('/api/v1/approval-steps/'.pendingMemoStep($id)->id.'/approve')->assertOk();
    actingAsUser($this->w->admin);
    $this->postJson('/api/v1/approval-steps/'.pendingMemoStep($id)->id.'/approve')->assertUnprocessable()->assertJsonValidationErrors('leave_type_id');

    expect(Memo::query()->findOrFail($id)->status->value)->toBe('pending')
        ->and(LeaveRequest::query()->where('employee_id', $this->w->employee->employee_id)->exists())->toBeFalse();
});

it('cancels the employee\'s own pending memos on termination (Q-CL2); converted memos and their open issues stay', function (): void {
    actingAsUser($this->w->employee);
    $problem = submitMemo(['type' => 'problem', 'subject' => 'تعطل التكييف'])->assertCreated()->json('data.id');
    approveMemoStep($problem, $this->w);
    actingAsUser($this->w->employee);
    $pending = submitMemo(['type' => 'leave', 'leave_type_id' => $this->unpaid->id, 'starts_on' => '2026-12-07'])->assertCreated()->json('data.id');
    actingAsUser($this->w->manager);
    $other = submitMemo(['type' => 'problem', 'subject' => 'مطالعة المدير'])->assertCreated()->json('data.id');

    actingAsUser($this->w->hr);
    $this->postJson("/api/v1/employees/{$this->w->employee->employee_id}/terminate", ['terminated_at' => '2026-12-01', 'termination_reason' => 'استقالة'])->assertOk();

    $cancelled = Memo::query()->findOrFail($pending);
    $converted = Memo::query()->findOrFail($problem);
    expect($cancelled->status->value)->toBe('cancelled')
        ->and($cancelled->approvalInstance()->firstOrFail()->cancel_reason)->toBe(__('memos.cancelled_end_of_service'))
        ->and($converted->status->value)->toBe('converted')
        ->and(Issue::query()->findOrFail($converted->converted_issue_id)->status->value)->toBe('open')
        ->and(Memo::query()->findOrFail($other)->status->value)->toBe('pending');

    // Each cancelled memo is a DONE clearance item; the converted memo and its issue are not items.
    $items = ClearanceItem::query()->where('subject_type', $cancelled->getMorphClass())->get();
    expect($items)->toHaveCount(1)
        ->and($items[0]->subject_id)->toBe($pending)
        ->and($items[0]->kind->value)->toBe('memo')
        ->and($items[0]->status->value)->toBe('done')
        ->and(ClearanceItem::query()->where('subject_id', $converted->converted_issue_id)->exists())->toBeFalse();
});
