<?php

declare(strict_types=1);

return [
    'read_only' => 'This candidate is read-only (converted to an employee, or purged).',
    'stage_not_allowed' => 'The candidate cannot move from this stage to the requested one.',
    'already_converted' => 'This candidate was already converted to an employee.',
    'convert_accepted_only' => 'Only an accepted candidate can be converted to an employee.',
    'cv_not_pdf' => 'The CV must be a PDF file.',
    'notifications' => [
        'recruitment_candidate_new' => ['title' => 'New candidate', 'body' => 'New candidate for :department: :candidate.'],
        'recruitment_interview_scheduled' => ['title' => 'Interview scheduled', 'body' => 'Interview with :candidate (:department) on :at.'],
        'recruitment_notes_added' => ['title' => 'Interview notes', 'body' => 'Interview notes were added for :candidate (:department).'],
    ],
];
