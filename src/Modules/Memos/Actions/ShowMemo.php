<?php

declare(strict_types=1);

namespace Modules\Memos\Actions;

use Modules\Memos\Models\Memo;

final class ShowMemo
{
    public const array RELATIONS = [
        'employee', 'submittedBy', 'leaveType', 'issue', 'attachments',
        'approvalInstance.submitter', 'approvalInstance.steps.assignedEmployee', 'approvalInstance.steps.decidedBy',
        'approvalInstance.steps.onBehalfOf', 'approvalInstance.events.actor',
    ];

    public function handle(Memo $memo): Memo
    {
        return $memo->load(self::RELATIONS);
    }
}
