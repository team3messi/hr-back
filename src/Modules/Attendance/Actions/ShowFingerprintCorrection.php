<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Modules\Attendance\Models\FingerprintCorrection;

/** Loads a correction with its approval steps, timeline and the punches it added. */
final class ShowFingerprintCorrection
{
    public const array RELATIONS = [
        'employee',
        'submittedBy',
        'punches',
        'approvalInstance.submitter',
        'approvalInstance.steps.assignedEmployee',
        'approvalInstance.steps.decidedBy',
        'approvalInstance.steps.onBehalfOf',
        'approvalInstance.events.actor',
    ];

    public function handle(FingerprintCorrection $correction): FingerprintCorrection
    {
        return $correction->load(self::RELATIONS);
    }
}
