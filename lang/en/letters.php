<?php

declare(strict_types=1);

return [
    'no_active_template' => 'There is no active letter template for this kind. Ask HR to activate one.',
    'unknown_placeholders' => 'Unknown placeholders: :names. Allowed: :allowed.',
    'not_draft' => 'Only a draft letter can be changed or issued.',
    'not_issued' => 'The letter has not been issued yet.',
    'cannot_acknowledge' => 'This letter cannot be acknowledged (not issued or already acknowledged).',
    'cannot_approve' => 'You cannot approve this letter (a letter to the CEO is approved by the Deputy CEO; nobody approves their own).',
    'cannot_draft_self' => 'You cannot draft a thank-you letter for yourself.',
    'cannot_decide' => 'You cannot decide this case (the Deputy CEO decides; the CEO for a case about the Deputy CEO; never your own case).',
    'warning_self' => 'You cannot act on a warning case about yourself.',
    'not_your_employee' => 'You can only recommend a warning for an employee of your department.',
    'wrong_status' => 'This step is not possible in the case\'s current status.',
    'response_closed' => 'A response can no longer be submitted for this case.',
    'response_window_over' => 'The response period (3 working days) has ended.',
    'levels' => [
        'note' => 'Note',
        'warning' => 'Warning',
        'final_warning' => 'Final warning',
    ],
    'notifications' => [
        'seat_backlog_warnings' => ['title' => 'Warning decisions waiting for you', 'body' => ':count warning case(s) wait for your decision.'],
        'seat_backlog_thank_you' => ['title' => 'Thank-you letters waiting for you', 'body' => ':count thank-you letter(s) wait for your approval.'],
        'thank_you_issued' => ['title' => 'You received a thank-you letter', 'body' => 'Thank-you letter :number was issued to you. Please open it and acknowledge receipt.'],
        'warning_recommended' => ['title' => 'Warning recommendation to review', 'body' => 'A manager recommended a warning for :employee.'],
        'warning_recorded' => ['title' => 'A case was recorded about you', 'body' => 'You may submit your response until :due.'],
        'warning_responded' => ['title' => 'Employee response received', 'body' => ':employee responded to a warning case.'],
        'warning_window_closed' => ['title' => 'Response period ended', 'body' => 'The response period of :employee\'s case has ended: you can propose a level.'],
        'warning_proposed' => ['title' => 'Warning proposal to decide', 'body' => 'HR proposed a level for :employee\'s case.'],
        'warning_decided' => ['title' => 'Warning case decided', 'body' => 'The Deputy CEO decided on :employee\'s case: please inform the employee.'],
        'warning_informed' => ['title' => 'Decision on your case', 'body' => 'A decision was made on the case recorded about you. Open it for the details.'],
        'warning_dismissed' => ['title' => 'Recommendation dismissed', 'body' => 'HR dismissed your warning recommendation for :employee. Open it for the reason.'],
        'warning_closed_for_recommender' => ['title' => 'Recommended case closed', 'body' => 'The case you recommended for :employee is closed.'],
    ],
];
