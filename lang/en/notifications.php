<?php

declare(strict_types=1);

return [
    'open' => 'Open in the HR portal',
    'request_types' => [
        'leave' => 'leave',
        'administrative_need' => 'administrative need',
        'fingerprint_correction' => 'fingerprint correction',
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
            'title' => 'Please acknowledge receipt',
            'body' => 'Handover :number was recorded. Please check the items and acknowledge receipt.',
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
        'follower_vacant' => [
            'title' => 'Custody follow-up person needed',
            'body' => ':employee was terminated and was the custody follow-up person of :department. Please appoint another.',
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
];
