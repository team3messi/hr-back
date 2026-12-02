<?php

declare(strict_types=1);

return [
    'open' => 'Open in the HR portal',
    'request_types' => [
        'leave' => 'leave',
        'administrative_need' => 'administrative need',
        'fingerprint_correction' => 'fingerprint correction',
        'store_item' => 'store item',
        'memo' => 'memo',
    ],
    'approval' => [
        'submitted_on_behalf' => [
            'title' => 'A request was submitted for you',
            'body' => ':submitter submitted a :type request on your behalf.',
        ],
        'step_activated' => [
            'title' => 'Request awaiting your decision',
            'body' => 'The :type request of :requester is waiting for your decision (:step).',
        ],
        'step_reminded' => [
            'title' => 'Reminder: request awaiting your decision',
            'body' => 'Reminder: the :type request of :requester is still waiting for your decision (:step).',
        ],
        'escalated_from_you' => [
            'title' => 'Request moved to the next level',
            'body' => 'The :type request of :requester was not decided in time and moved to the next level.',
        ],
        'escalated' => [
            'title' => 'Your request moved to the next level',
            'body' => 'The :type request of :requester was not decided in time and moved to the next approver (:step).',
        ],
        'approved' => [
            'title' => 'Request approved',
            'body' => 'The :type request of :requester was approved.',
            'body_with_note' => 'The :type request of :requester was approved. Note: :note',
        ],
        'completed' => [
            'title' => 'Request completed',
            'body' => 'The :type request of :requester was completed.',
            'body_with_note' => 'The :type request of :requester was completed. Note: :note',
        ],
        'rejected' => [
            'title' => 'Request rejected',
            'body' => 'The :type request of :requester was rejected.',
            'body_with_note' => 'The :type request of :requester was rejected. Reason: :note',
        ],
        'withdrawn' => [
            'title' => 'Request withdrawn',
            'body' => 'The :type request of :requester was withdrawn.',
            'body_with_note' => 'The :type request of :requester was withdrawn. Reason: :note',
        ],
        'cancelled' => [
            'title' => 'Request cancelled',
            'body' => 'The :type request of :requester was cancelled.',
            'body_with_note' => 'The :type request of :requester was cancelled. Reason: :note',
        ],
    ],
    // Approval progress for the requester (receipt and intermediate steps; never the approvers' names).
    'approval_progress' => [
        'received' => [
            'title' => 'Request received',
            'body' => 'Your :type request was received and is waiting for: :step.',
        ],
        'advanced' => [
            'title' => 'Your request moved forward',
            'body' => 'The :type request of :requester passed ":done" and is now waiting for: :step.',
        ],
    ],

    // Custody returns, department counts and handover reminders (notifications build).
    'custody_return' => [
        'awaiting_decision' => [
            'title' => 'Damaged item returned: decision needed',
            'body' => ':quantity × :item came back damaged and waits for your decision (repair or write-off).',
        ],
        'decided' => [
            'title' => 'Decision on a damaged item',
            'body' => 'The damaged :item (:quantity) you returned was :decision.',
        ],
        'decisions' => [
            'repaired' => 'repaired and returned to stock',
            'written_off' => 'written off',
        ],
    ],
    'handover_reminder' => [
        'due' => [
            'title' => 'Please confirm a handover',
            'body' => 'You have not yet confirmed receiving handover :number. Please check the items and confirm.',
        ],
    ],

    'attendance_absent' => [
        'employee' => [
            'title' => 'Recorded absent',
            'body' => 'You were recorded absent (unexcused) on :date. If this is wrong, submit leave or a fingerprint correction.',
        ],
        'manager' => [
            'title' => 'Team member absent',
            'body' => ':employee was recorded absent (unexcused) on :date.',
        ],
    ],
    'attendance_incomplete' => [
        'employee' => [
            'title' => 'Missing punch',
            'body' => 'Your attendance on :date has only one punch. Submit a fingerprint correction by :deadline.',
        ],
        'employee_no_deadline' => [
            'title' => 'Missing punch',
            'body' => 'Your attendance on :date has only one punch. Contact HR to correct it.',
        ],
    ],
    'attendance_lateness' => [
        'manager' => [
            'title' => 'Lateness warning',
            'body' => 'Late arrival and early leave of :employee reached :minutes minutes in :month (threshold: :threshold minutes).',
        ],
    ],
    'leave_generic' => 'leave',
    'leave_recorded' => [
        'employee' => [
            'title' => 'Leave recorded for you',
            'body' => 'HR recorded your :type from :from to :to.',
        ],
        'manager' => [
            'title' => 'Leave recorded for your team',
            'body' => 'HR recorded :type for :requester from :from to :to.',
        ],
    ],
    'leave_cancelled' => [
        'hr' => [
            'title' => 'Approved leave cancelled',
            'body' => 'The approved :type of :requester (:from to :to) was cancelled before it started. The days are back in the balance.',
        ],
    ],
    'leave_refunded' => [
        'reasons' => [
            'holiday' => 'they became an official holiday',
            'weekend' => 'they became a weekend day',
        ],
        'all' => [
            'title' => 'Leave days refunded',
            'body' => ':amount day(s) of the :type of :requester (:dates) were refunded because :why.',
        ],
    ],
    'leave_attachment_missing' => [
        'requester' => [
            'title' => 'Please upload the required document',
            'body' => 'Your :type (:from to :to) is waiting for its document (e.g. the medical report). HR cannot give final approval until it is uploaded.',
        ],
        'approver' => [
            'title' => 'Leave waiting for its document',
            'body' => 'The :type of :requester (:from to :to) has no required document yet. Final approval is blocked until it is attached.',
        ],
    ],
    'store' => [
        'ready_for_handover' => [
            'title' => 'Item request ready to hand over',
            'body' => 'The item request of :requester is approved and ready to hand over.',
        ],
        'handover_recorded' => [
            'title' => 'Custody handed over to you',
            'body' => 'Handover :number was recorded and the items are now in your custody.',
        ],
        'stock_below_minimum' => [
            'title' => 'Low stock',
            'body' => 'Stock of :item is :current (minimum :minimum).',
        ],
        'custody_import_summary' => [
            'title' => 'Custody imported in your name',
            'body' => ':count custody records were imported in your name from the store workbook: :items. You can dispute them until :until.',
        ],
        'import_applied' => [
            'title' => 'Import applied',
            'body' => 'The file :file was applied.',
        ],
        'import_failed' => [
            'title' => 'Import could not be applied',
            'body' => 'The file :file could not be applied. Check the errors in the preview.',
        ],
    ],
    'custody' => [
        'count_due' => [
            'title' => 'Inventory count due',
            'body' => 'The shared custody of :department must be counted (due :due, within 3 working days).',
        ],
        'count_reminder' => [
            'title' => 'Reminder: inventory count',
            'body' => 'The inventory count of :department (due :due) is not submitted yet.',
        ],
        'count_overdue' => [
            'title' => 'Inventory count overdue',
            'body' => 'The inventory count of :department (due :due) was not submitted within 3 working days.',
        ],
        'terminated_with_custody' => [
            'title' => 'Terminated employee holds custody',
            'body' => ':employee was terminated and still holds :count open custody item(s).',
        ],
    ],
    'fault_report' => [
        'submitted' => [
            'title' => 'New fault report',
            'body' => ':reporter reported a fault: :item.',
        ],
        'status_changed' => [
            'title' => 'Fault report updated',
            'body' => 'Your fault report ":item" is now: :status.',
            'body_with_note' => 'Your fault report ":item" is now: :status. Note: :note',
        ],
    ],
    'circular' => [
        'published' => [
            'title' => 'New circular',
            'body' => 'Circular :number: :title',
            'body_ack' => 'Circular :number: :title. Please read and acknowledge it.',
        ],
        'withdrawn' => [
            'title' => 'Circular withdrawn',
            'body' => 'Circular :number (:title) was withdrawn.',
        ],
        'ack_reminder' => [
            'title' => 'Reminder: acknowledge a circular',
            'body' => 'Please acknowledge circular :number: :title.',
        ],
    ],
    'contract_renewal' => [
        'seat_waiting' => [
            'title' => 'Renewal decisions waiting for you',
            'body' => ':count contract renewal case(s) are waiting for your decision.',
        ],
        'decision_seat_vacant' => [
            'title' => 'Renewal decision overdue: decision-maker seat vacant',
            'body' => 'The renewal decision for :employee (contract ends :ends_on) was due on :due, but the seat that decides it is vacant. The case stays pending until the seat is filled.',
        ],
        'recommended' => [
            'title' => 'Contract renewal: decision needed',
            'body' => 'HR recommends ":recommendation" for :employee (contract ends :ends_on). Please decide by :due.',
        ],
        'remind_inform' => [
            'title' => 'Reminder: inform the employee',
            'body' => 'The renewal decision for :employee (:decision) has not been communicated to the employee yet.',
        ],
        'inform_overdue' => [
            'title' => 'Renewal decision not yet communicated',
            'body' => 'HR has not yet informed :employee of the renewal decision (:decision) within the deadline.',
        ],
        'opened' => [
            'title' => 'Contract ending soon',
            'body' => 'The contract of :employee ends on :ends_on. HR recommendation needed; Administration decides by :due.',
        ],
        'remind_hr' => [
            'title' => 'Reminder: contract renewal recommendation',
            'body' => 'The renewal case of :employee (contract ends :ends_on) is still waiting for HR\'s recommendation.',
        ],
        'remind_administration' => [
            'title' => 'Overdue: contract renewal decision',
            'body' => 'The renewal decision for :employee (contract ends :ends_on) was due on :due.',
        ],
        'decided' => [
            'title' => 'Contract renewal decided',
            'body' => 'Administration decided: :decision for :employee. Please inform the employee.',
        ],
        'informed' => [
            'title' => 'Your contract',
            'body' => 'Decision on your contract ending :ends_on: :decision.',
        ],
    ],
    'issue' => [
        'status_changed' => [
            'title' => 'Issue updated',
            'body' => 'Issue :number ":title" is now: :status.',
            'body_with_note' => 'Issue :number ":title" is now: :status. Note: :note',
        ],
    ],

    // G-30: a push endpoint on an internal host is refused.
    'push_endpoint_internal' => 'The push endpoint must be a public push service address (no IP address, internal host or custom port).',
    // #18: schedule overrides waiting for a second person, delegations, thank-you letters awaiting approval.
    'schedule_override' => [
        'pending_create' => ['title' => 'Schedule exception awaiting approval', 'body' => 'The new schedule exception ":name" is waiting for your approval.'],
        'pending_changes' => ['title' => 'Schedule exception change awaiting approval', 'body' => 'A change to the schedule exception ":name" is waiting for your approval.'],
        'pending_deletion' => ['title' => 'Schedule exception deletion awaiting approval', 'body' => 'Deleting the schedule exception ":name" is waiting for your approval.'],
        'approved' => ['title' => 'Schedule exception approved', 'body' => 'Your request on the schedule exception ":name" was approved.'],
        'rejected' => [
            'title' => 'Schedule exception rejected',
            'body' => 'Your request on the schedule exception ":name" was rejected.',
            'body_with_note' => 'Your request on the schedule exception ":name" was rejected: :note',
        ],
        'withdrawn' => ['title' => 'Schedule exception request withdrawn', 'body' => 'Your request on the schedule exception ":name" was withdrawn.'],
    ],
    'delegation' => [
        'created_to_you' => ['title' => 'Approvals delegated to you', 'body' => ':delegator delegated their approvals to you from :from to :to.'],
        'created_for_you' => ['title' => 'Your approvals were delegated', 'body' => 'Your approvals were delegated to :delegate from :from to :to.'],
        'revoked_to_you' => ['title' => 'Delegation ended', 'body' => 'The delegation of :delegator\'s approvals to you (:from to :to) was revoked.'],
        'revoked_for_you' => ['title' => 'Your delegation was revoked', 'body' => 'The delegation of your approvals to :delegate (:from to :to) was revoked.'],
    ],
    'thank_you' => [
        'awaiting_approval' => ['title' => 'Thank-you letter awaiting approval', 'body' => 'A thank-you letter for :employee is waiting for your approval.'],
    ],
    'leave_year_end_due' => [
        'title' => 'Choose what happens to your :year leave balance',
        'body' => 'You can now carry the remaining days over to next year or take them as a payout, until :date. Without a choice they become a payout.',
    ],
    'leave_year_end_last_call' => [
        'title' => 'Last reminder: your :year leave balance',
        'body' => 'You have not chosen yet between carrying the remaining days over and a payout. You can choose until :date; after that they become a payout.',
    ],
    'leave_payout_approved' => [
        'title' => 'Leave payout approved',
        'body' => 'HR approved the payout of :days days of :type for :year.',
        'body_note' => 'HR approved the payout of :days days of :type for :year. Note: :note',
    ],
    'leave_payout_rejected' => [
        'title' => 'Leave payout rejected and carried over',
        'body' => 'The payout of :days days of :type for :year was rejected; the days were carried over to next year.',
        'body_note' => 'The payout of :days days of :type for :year was rejected; the days were carried over to next year. Reason: :note',
    ],
];
