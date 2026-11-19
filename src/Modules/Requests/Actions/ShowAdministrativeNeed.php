<?php

declare(strict_types=1);

namespace Modules\Requests\Actions;

use Modules\Requests\Models\AdministrativeNeed;

/** Loads an administrative need with its attachments, approval steps and timeline. */
final class ShowAdministrativeNeed
{
    /** Relations of the detail view. */
    public const array RELATIONS = [
        'employee',
        'submittedBy',
        'completedBy',
        'attachments',
        'approvalInstance.submitter',
        'approvalInstance.steps.assignedEmployee',
        'approvalInstance.steps.decidedBy',
        'approvalInstance.steps.onBehalfOf',
        'approvalInstance.events.actor',
    ];

    public function handle(AdministrativeNeed $need): AdministrativeNeed
    {
        return $need->load(self::RELATIONS);
    }
}
