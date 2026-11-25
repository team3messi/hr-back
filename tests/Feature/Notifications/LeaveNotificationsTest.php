<?php

declare(strict_types=1);

use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Storage;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Leave\Events\LeaveAttachmentMissing;
use Modules\Leave\Events\LeaveCancelled;
use Modules\Leave\Events\LeaveRecorded;
use Modules\Leave\Events\LeaveRefunded;
use Modules\Leave\Models\LeaveRequest;
use Modules\Leave\Models\LeaveType;
use Modules\Workflow\Services\ApprovalEngine;

require_once __DIR__.'/../Requests/needs_helpers.php';

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-11-19 10:00:00');
    $this->w = needsWorld();
    $this->w->employee->employee->update(['full_name_ar' => 'سارة علي', 'full_name_en' => 'Sara Ali']);
    $this->sick = LeaveType::factory()->create(['name_ar' => 'إجازة صحية', 'name_en' => 'health leave', 'attachment_restricted' => true]);
    $this->annual = LeaveType::factory()->create(['name_ar' => 'إجازة سنوية', 'name_en' => 'yearly leave', 'attachment_restricted' => false]);
});

function makeLeaveRequest(User $employee, LeaveType $type, array $attributes = []): LeaveRequest
{
    return LeaveRequest::factory()->create([
        'employee_id' => $employee->employee_id,
        'leave_type_id' => $type->id,
        'starts_on' => '2026-11-22',
        'ends_on' => '2026-11-24',
        'reason' => 'سبب خاص جداً',
        ...$attributes,
    ]);
}

/** @return list<array<string, mixed>> */
function leaveInboxOf(User $user): array
{
    return $user->notifications()->reorder()->orderBy('created_at')->orderBy('id')->get()->map(fn ($n) => $n->data)->all();
}

describe('LeaveRecorded', function () {
    it('tells the employee (with the type) and the current manager (without a restricted type, never the reason)', function () {
        $this->w->employee->update(['locale' => 'en']);
        $this->w->manager->update(['locale' => 'en']);
        $leave = makeLeaveRequest($this->w->employee, $this->sick);

        event(new LeaveRecorded($leave->id));

        expect(leaveInboxOf($this->w->employee))->toHaveCount(1)
            ->and(leaveInboxOf($this->w->employee)[0])->toMatchArray([
                'kind' => 'leave_recorded',
                'body' => 'HR recorded your health leave from 2026-11-22 to 2026-11-24.',
                'subject_type' => 'leave_request',
                'url_path' => "/requests/leave_request/{$leave->id}",
            ])
            ->and(leaveInboxOf($this->w->manager)[0]['body'])->toBe('HR recorded leave for Sara Ali from 2026-11-22 to 2026-11-24.')
            ->and(json_encode(leaveInboxOf($this->w->manager), JSON_UNESCAPED_UNICODE))->not->toContain('health')->not->toContain('صحية')->not->toContain('سبب خاص')
            ->and(leaveInboxOf($this->w->topManager))->toBe([]);
    });

    it('shows a non-restricted type to the manager', function () {
        event(new LeaveRecorded(makeLeaveRequest($this->w->employee, $this->annual)->id));

        expect(leaveInboxOf($this->w->manager)[0]['body'])->toBe('سجّلت الموارد البشرية إجازة سنوية لـ سارة علي من 2026-11-22 إلى 2026-11-24.');
    });

    it('tells the next manager up when the employee manages their own department', function () {
        event(new LeaveRecorded(makeLeaveRequest($this->w->manager, $this->annual)->id));

        expect(array_column(leaveInboxOf($this->w->topManager), 'kind'))->toBe(['leave_recorded'])
            ->and(array_column(leaveInboxOf($this->w->manager), 'kind'))->toBe(['leave_recorded']); // as the employee
    });
});

describe('LeaveCancelled', function () {
    it('tells active hr users except the one who cancelled', function () {
        $otherHr = moveUserToDepartment(userWithRoleList(Role::Hr), $this->w->ops);
        $inactiveHr = tap(userWithRoleList(Role::Hr))->update(['is_active' => false]);
        $leave = makeLeaveRequest($this->w->employee, $this->sick);

        event(new LeaveCancelled($leave->id, $this->w->hr->id));

        expect(array_column(leaveInboxOf($otherHr), 'kind'))->toBe(['leave_cancelled'])
            ->and(leaveInboxOf($otherHr)[0]['body'])->toBe('أُلغيت إجازة صحية الموافق عليها الخاصة بـ سارة علي (من 2026-11-22 إلى 2026-11-24) قبل بدئها، وأُعيدت الأيام إلى الرصيد.')
            ->and(leaveInboxOf($this->w->hr))->toBe([])
            ->and(leaveInboxOf($inactiveHr))->toBe([])
            ->and(leaveInboxOf($this->w->employee))->toBe([])
            ->and(leaveInboxOf($this->w->manager))->toBe([]);
    });

    it('tells every hr user when the employee cancelled it', function () {
        event(new LeaveCancelled(makeLeaveRequest($this->w->employee, $this->annual)->id, $this->w->employee->id));

        expect(array_column(leaveInboxOf($this->w->hr), 'kind'))->toBe(['leave_cancelled']);
    });
});

describe('LeaveRefunded', function () {
    it('tells the employee and hr how many days came back and why', function () {
        $this->w->hr->update(['locale' => 'en']);
        $leave = makeLeaveRequest($this->w->employee, $this->annual);

        event(new LeaveRefunded($leave->id, ['2026-11-23', '2026-11-24'], 1.5, 'holiday'));

        expect(leaveInboxOf($this->w->hr)[0])->toMatchArray([
            'kind' => 'leave_refunded',
            'body' => '1.5 day(s) of the yearly leave of Sara Ali (2026-11-23، 2026-11-24) were refunded because they became an official holiday.',
        ])
            ->and(leaveInboxOf($this->w->employee)[0]['body'])->toBe('استُرجع 1.5 يوم من إجازة سنوية الخاصة بـ سارة علي (2026-11-23، 2026-11-24) لأنها أصبحت عطلة رسمية.')
            ->and(leaveInboxOf($this->w->manager))->toBe([]);
    });

    it('explains a weekend change', function () {
        $this->w->employee->update(['locale' => 'en']);

        event(new LeaveRefunded(makeLeaveRequest($this->w->employee, $this->annual)->id, ['2026-11-21'], 1.0, 'weekend'));

        expect(leaveInboxOf($this->w->employee)[0]['body'])->toEndWith('(2026-11-21) were refunded because they became a weekend day.')
            ->toStartWith('1 day(s)');
    });
});

describe('LeaveAttachmentMissing', function () {
    it('asks the requester for the document and tells the waiting HR approvers that final approval is blocked', function () {
        $this->w->employee->update(['locale' => 'en']);
        $leave = makeLeaveRequest($this->w->employee, $this->sick);
        $engine = app(ApprovalEngine::class);
        $instance = $engine->submit($leave, $this->w->employee);
        $engine->approve($instance->steps()->where('status', 'pending')->firstOrFail(), $this->w->manager);
        $this->w->hr->notifications()->delete(); // drop the "awaiting your decision" message

        event(new LeaveAttachmentMissing($leave->id));

        expect(collect(leaveInboxOf($this->w->employee))->last())->toMatchArray([
            'kind' => 'leave_attachment_missing',
            'title' => 'Please upload the required document',
            'url_path' => "/requests/leave_request/{$leave->id}",
        ])
            ->and(leaveInboxOf($this->w->hr))->toHaveCount(1)
            ->and(leaveInboxOf($this->w->hr)[0]['body'])->toBe('طلب إجازة صحية الخاص بـ سارة علي (من 2026-11-22 إلى 2026-11-24) لم يُرفق به المستند المطلوب بعد. الموافقة النهائية متوقفة حتى إرفاقه.')
            ->and(array_column(leaveInboxOf($this->w->deputy), 'kind'))->not->toContain('leave_attachment_missing')
            ->and(array_column(leaveInboxOf($this->w->manager), 'kind'))->not->toContain('leave_attachment_missing');
    });

    it('only tells the requester when no step is waiting', function () {
        $leave = makeLeaveRequest($this->w->employee, $this->sick);

        event(new LeaveAttachmentMissing($leave->id));

        expect(array_column(leaveInboxOf($this->w->employee), 'kind'))->toBe(['leave_attachment_missing'])
            ->and(leaveInboxOf($this->w->hr))->toBe([]);
    });

    it('ignores an unknown leave request', function () {
        event(new LeaveAttachmentMissing('0195f3b0-0000-7000-8000-000000000000'));

        expect(DatabaseNotification::query()->count())->toBe(0);
    });
});
