<?php

declare(strict_types=1);

namespace Modules\Requests\Services;

use Illuminate\Support\Facades\Gate;
use Modules\Identity\Models\User;
use Modules\Requests\Enums\AdministrativeNeedStatus;
use Modules\Requests\Models\AdministrativeNeed;
use Modules\Requests\Models\FaultReport;
use Modules\Workflow\Enums\InstanceStatus;
use Modules\Workflow\Models\ApprovalInstance;

/**
 * F3 (Phase 10): what the viewer may do NOW on an administrative need or a fault report, from the same policy methods
 * the endpoints use plus each action's state rule. A flag never depends on the request body (M-3) and reads only the
 * record itself (M-1). true ⇔ the route would answer 2xx.
 */
final class RequestAbilities
{
    /** @return array{withdraw: bool} */
    public static function forNeed(?User $viewer, AdministrativeNeed $need): array
    {
        $instance = $need->approvalInstance;

        return [
            // WithdrawAdministrativeNeed: pending, on a pending approval instance; the requester or the submitter.
            'withdraw' => $viewer instanceof User
                && $need->status === AdministrativeNeedStatus::Pending
                && $instance instanceof ApprovalInstance && $instance->status === InstanceStatus::Pending
                && Gate::forUser($viewer)->allows('withdraw', $need),
        ];
    }

    /** @return array{status: bool} */
    public static function forFaultReport(?User $viewer, FaultReport $report): array
    {
        return [
            // ChangeFaultReportStatus: fault_reports.manage, while the report is not final (resolved / closed_not_fault).
            'status' => $viewer instanceof User && ! $report->status->isFinal() && Gate::forUser($viewer)->allows('changeStatus', $report),
        ];
    }
}
