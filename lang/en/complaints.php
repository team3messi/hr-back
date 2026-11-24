<?php

return [
    'channels' => [
        'department_manager' => 'Department manager',
        'hr' => 'Administration & HR',
        'ceo' => 'CEO',
        'deputy_ceo' => 'Deputy CEO',
    ],

    'complainant_not_employee' => 'Only an active employee can file a complaint.',
    'related_not_own' => 'You can only refer to one of your own earlier complaints.',
    'accused_count' => 'Choose between 1 and :max people or departments to complain against.',
    'accused_duplicate' => 'This person or department is already in the list.',
    'accused_unknown' => 'This person or department can not be selected.',
    'cannot_accuse_self' => 'You can not file a complaint against yourself.',
    'no_handler' => 'Nobody can handle this complaint right now. Please contact management directly.',
    'ceo_not_accusable' => 'The CEO cannot be named in a complaint, directly or through a department the CEO manages.',
    'contact_management' => 'This complaint can not be handled in the system (the Deputy CEO is concerned too). Please contact management directly.',
    'not_allowed' => 'You can not do this on this complaint.',
    'too_many_requests' => 'Too many requests. Please try again later.',
    'closed' => 'This complaint is closed and can not be changed (a new complaint may refer to it).',
    'raise_only' => 'The level can only be raised, never lowered.',
    'ceo_accused_only' => 'The Deputy CEO channel is only for complaints against the CEO.',
    'not_forwardable' => 'Only a normal complaint still with the department manager can be forwarded.',
    'assignee_not_handler' => 'This user can not handle this complaint.',
    'closing_note_required' => 'A closing note is required.',
    'disclose_after_closing' => 'The outcome can only be disclosed after closing.',
    'disclose_not_allowed' => 'The outcome can only be disclosed to an accused person or the accused\'s manager.',
    'delegation_channel' => 'Only the CEO channel can be delegated.',
    'delegate_invalid' => 'Choose another active user as the delegate.',
    'delegate_deputy' => 'The Deputy CEO can not be a complaint delegate (the two executive seats stay separate).',
    'delegate_hr' => 'The delegate must be an active employee outside Administration & HR.',
    'delegation_dates' => 'The delegation must start today or later and end on or after its start.',
    'delegation_overlap' => 'You already have a delegation for these dates.',
    'delegation_not_revocable' => 'This delegation is already revoked or has ended.',

    'interaction' => [
        'closed' => 'This complaint is closed: nothing can be added to it.',
        'internal_not_allowed' => 'Only the complaint handlers can write internal notes.',
        'invalid_message' => 'The file must belong to one of your messages on this complaint, with the same audience.',
    ],

    'notifications' => [
        'needs_attention' => ['title' => 'A complaint needs your attention', 'body' => 'Open the complaints page to review it.'],
        'complainant_update' => ['title' => 'Update on your complaint', 'body' => 'There is a new update on your complaint.'],
        'handler_update' => ['title' => 'New activity on a complaint', 'body' => 'A complaint you handle has a new message.'],
        'closed' => ['title' => 'Your complaint was closed', 'body' => 'Open it to read the closing note.'],
        'overdue' => ['title' => 'A complaint is overdue', 'body' => 'A complaint has passed its deadline and needs action.'],
        'disclosed' => ['title' => 'A complaint outcome was shared with you', 'body' => 'Open it to read the outcome.'],
        'unhandled' => ['title' => 'A complaint is waiting', 'body' => 'A complaint has no available handler in Administration & HR and is waiting. Please make sure an HR member can take it.'],
    ],
];
