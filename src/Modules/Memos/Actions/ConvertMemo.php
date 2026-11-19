<?php

declare(strict_types=1);

namespace Modules\Memos\Actions;

use Carbon\CarbonImmutable;
use LogicException;
use Modules\Identity\Models\User;
use Modules\Leave\Actions\SubmitLeaveRequest;
use Modules\Leave\Models\LeaveType;
use Modules\Leave\Services\LeaveSpec;
use Modules\Memos\Enums\IssueStatus;
use Modules\Memos\Enums\MemoStatus;
use Modules\Memos\Enums\MemoType;
use Modules\Memos\Models\Issue;
use Modules\Memos\Models\Memo;
use Modules\Shared\Services\DocumentNumber;

/**
 * Converts an approved memo (inside the engine's final-approval transaction, decisions #17/#18):
 *  - leave → an APPROVED leave request recorded by the final approver through Leave's record path (eligibility,
 *    balance and overlap still apply: their 422 rolls the approval back, the memo stays pending);
 *  - problem → a new open issue (IS-YYYY-NNNN) with a first history entry.
 */
final readonly class ConvertMemo
{
    public function __construct(
        private SubmitLeaveRequest $leave,
        private DocumentNumber $numbers,
    ) {}

    public function handle(Memo $memo, User $approver): void
    {
        if ($memo->type === MemoType::Leave) {
            $type = LeaveType::query()->findOrFail($memo->leave_type_id ?? throw new LogicException('A leave memo has a leave type (DB check).'));
            $startsOn = $memo->starts_on ?? throw new LogicException('A leave memo has dates (DB check).');

            $request = $this->leave->handle(
                $approver,
                $memo->employee,
                $type,
                new LeaveSpec(
                    CarbonImmutable::parse($startsOn->toDateString()),
                    $memo->ends_on === null ? null : CarbonImmutable::parse($memo->ends_on->toDateString()),
                    $memo->starts_at === null ? null : substr($memo->starts_at, 0, 5),
                    $memo->ends_at === null ? null : substr($memo->ends_at, 0, 5),
                ),
                $memo->subject,
                [],
                recordApproved: true,
            );

            $memo->forceFill(['status' => MemoStatus::Converted, 'converted_leave_request_id' => $request->id])->save();

            return;
        }

        $issue = Issue::query()->create([
            'number' => $this->numbers->next('issue', 'IS'),
            'reporter_employee_id' => $memo->employee_id,
            'memo_id' => $memo->id,
            'title' => $memo->subject,
            'description' => $memo->body,
            'status' => IssueStatus::Open,
        ]);
        $issue->statusChanges()->create(['from_status' => null, 'to_status' => IssueStatus::Open, 'changed_by_user_id' => $approver->id, 'created_at' => now()]);

        $memo->forceFill(['status' => MemoStatus::Converted, 'converted_issue_id' => $issue->id])->save();
    }
}
