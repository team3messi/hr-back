<?php

declare(strict_types=1);

return [
    'fault_status' => [
        'open' => 'Open',
        'in_progress' => 'In progress',
        'resolved' => 'Resolved',
        'closed_not_fault' => 'Closed (not a fault)',
    ],
    'need_status' => [
        'pending' => 'Pending',
        'completed' => 'Completed',
        'rejected' => 'Rejected',
        'cancelled' => 'Withdrawn',
    ],
    'employee_terminated' => 'This employee is terminated: no new requests can be submitted for them.',
    'restricted_copy_visible' => 'A restricted file (e.g. a medical report) cannot be copied into a document type that managers can see.',
    'cancelled_terminated' => 'Cancelled: the employee was terminated.',
    'not_pending' => 'This request is no longer pending.',
    'invalid_status_change' => 'A fault report cannot move from ":from" to ":to".',
    'note_required_not_fault' => 'Explain why this is not a fault.',
    'history' => [
        'item_request_title' => '{0} No items|{1} 1 item|[2,*] :count items',
        'fingerprint_title' => 'Fingerprint correction for :date',
    ],

    // P-A06: a malformed keyset cursor.
    'invalid_cursor' => 'The page cursor is not valid.',
];
