<?php

declare(strict_types=1);

return [
    'reply_invalid' => 'Only an outgoing letter can answer an incoming letter you can see.',
    'closed_read_only' => 'This letter is closed: reopen it first.',
    'concerns_only_grow' => 'People concerned by a letter can be added but not removed.',
    'assignee_not_allowed' => 'One or more of these users cannot be assigned to this letter.',
    'status_invalid' => 'This status change is not allowed.',
    'too_many_files' => 'A letter can have at most :max attachments.',
    'file_type' => 'The file must be a PDF, JPG or PNG (checked by its content).',
    'notifications' => [
        'correspondence_assigned' => [
            'plain' => ['title' => 'Correspondence assigned to you', 'body' => 'Correspondence :number was assigned to you: :subject'],
            'confidential' => ['title' => 'Confidential letter assigned to you', 'body' => 'A confidential letter was assigned to you.'],
        ],
        'correspondence_due_soon' => [
            'plain' => ['title' => 'Correspondence due soon', 'body' => 'Correspondence :number is due on the next working day: :subject'],
            'confidential' => ['title' => 'Confidential letter due soon', 'body' => 'A confidential letter assigned to you is due on the next working day.'],
        ],
        'correspondence_overdue' => [
            'plain' => ['title' => 'Correspondence overdue', 'body' => 'Correspondence :number is past its due date: :subject'],
            'confidential' => ['title' => 'Confidential letter overdue', 'body' => 'A confidential letter is past its due date.'],
        ],
    ],
];
