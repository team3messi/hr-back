<?php

declare(strict_types=1);

namespace Modules\Store\Actions;

use Modules\Store\Models\ItemRequest;

final class ShowItemRequest
{
    public const array RELATIONS = [
        'employee.department',
        'forDepartment',
        'submittedBy',
        'lines.item',
        'handovers',
        'approvalInstance.submitter',
        'approvalInstance.steps.assignedEmployee',
        'approvalInstance.steps.decidedBy',
        'approvalInstance.steps.onBehalfOf',
        'approvalInstance.events.actor',
    ];

    public function handle(ItemRequest $request): ItemRequest
    {
        return $request->load(self::RELATIONS);
    }
}
