<?php

return [
    'delegation_revoked_terminated' => 'The employee who gave this delegation left the company.',
    'delegate_self' => "You cannot make yourself another manager's delegate.",
    'no_active_chain' => 'No active approval chain is set up for this type of request.',
    'already_submitted' => 'This request has already been submitted for approval.',
    'no_eligible_approver' => 'Nobody can approve this request: the requester cannot approve their own request.',
    'step_not_pending' => 'This step is no longer waiting for a decision.',
    'cannot_decide' => 'You cannot decide this step.',
    'reason_required' => 'A reason is required to reject a request.',
    'not_cancellable' => 'This request can no longer be cancelled.',
    'not_withdrawable' => 'This request can no longer be withdrawn: it has already been decided.',
    'requester_inactive' => 'Requests cannot be submitted for an employee whose service has ended.',
    'not_completable' => 'Only an approved request can be completed.',
    'escalate_after_reminder' => 'The escalation must come after the reminder (more working days).',
    'delegator_not_manager' => 'Only a department manager can delegate approvals.',
    'delegation_overlap' => 'This manager already has a delegation in these dates.',
    'delegation_not_revocable' => 'This delegation is already revoked or has ended.',
];
