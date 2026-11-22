<?php

declare(strict_types=1);

namespace Modules\Clearance\Enums;

/** What a clearance item checks (PHASE_11_PLAN §3). Never a complaint (complaints continue under V22). */
enum ClearanceItemKind: string
{
    case CustodyRecord = 'custody_record';
    case ItemRequest = 'item_request';
    case LeaveRequest = 'leave_request';
    case AdministrativeNeed = 'administrative_need';
    case FingerprintCorrection = 'fingerprint_correction';
    case Memo = 'memo';
    case ScheduleOverride = 'schedule_override';
    case Delegation = 'delegation';
    case EvaluationAsEvaluator = 'evaluation_as_evaluator';
    case CustodyFollower = 'custody_follower';
    case Manual = 'manual';

    /**
     * Closed only by the flow that owns the subject, never by hand: custody by the return / write-off / transfer;
     * the custody-follower and evaluator items when another person is appointed / the evaluation is reassigned (the
     * clearance itself never reassigns anything).
     */
    public function closedByOwnFlow(): bool
    {
        return in_array($this, [self::CustodyRecord, self::CustodyFollower, self::EvaluationAsEvaluator], true);
    }

    /** The lang key of the 422 answer to a manual resolve of a closedByOwnFlow() item. */
    public function ownFlowMessage(): string
    {
        return $this === self::CustodyRecord ? 'clearance.custody_item_by_custody_flows' : 'clearance.item_by_reassignment';
    }
}
