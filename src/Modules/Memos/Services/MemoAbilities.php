<?php

declare(strict_types=1);

namespace Modules\Memos\Services;

use Modules\Identity\Models\User;
use Modules\Memos\Enums\MemoStatus;
use Modules\Memos\Models\Issue;
use Modules\Memos\Models\Memo;
use Modules\Memos\Policies\MemoPolicy;
use Modules\Workflow\Enums\InstanceStatus;
use Modules\Workflow\Models\ApprovalInstance;

/**
 * F3 (Phase 10): what the viewer may do NOW on a memo or an issue, from the same MemoPolicy methods the controller uses
 * plus each action's state rule (M-3: never the body). true ⇔ the route would answer 2xx.
 */
final class MemoAbilities
{
    /** @return array{withdraw: bool} */
    public static function forMemo(?User $viewer, Memo $memo): array
    {
        $instance = $memo->approvalInstance;

        return [
            // WithdrawMemo: pending, on a pending approval instance; the employee or the submitter.
            'withdraw' => $viewer instanceof User
                && $memo->status === MemoStatus::Pending
                && $instance instanceof ApprovalInstance && $instance->status === InstanceStatus::Pending
                && app(MemoPolicy::class)->withdraw($viewer, $memo),
        ];
    }

    /** @return array{status: bool} */
    public static function forIssue(?User $viewer, Issue $issue): array
    {
        return [
            // ChangeIssueStatus: issues.manage, while the issue is not final (resolved / closed).
            'status' => $viewer instanceof User && ! $issue->status->isFinal() && app(MemoPolicy::class)->manageIssues($viewer),
        ];
    }
}
