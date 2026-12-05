<?php

declare(strict_types=1);

return [
    'already_submitted' => 'This report has already been submitted and can no longer be changed.',
    'notifications' => [
        'report_pending' => 'the department report is not submitted yet',
        'report_done' => 'the department report is submitted',
        'report_submitted' => [
            'title' => 'Department report submitted',
            'body' => ':department submitted its monthly report for :month.',
        ],
        'month_end' => [
            'title' => 'Monthly evaluations and department report',
            'body' => 'The month :month ends today. On the 1st you will have :evaluations evaluation(s) to complete and the report of :departments department(s) to submit, by :deadline.',
        ],
        'reminder_line' => ':department: :remaining evaluation(s) remaining, :report',
        'reminder' => [
            'title' => 'Monthly evaluations and report pending',
            'body' => 'Incomplete for :month: :departments. Deadline: :deadline.',
        ],
        'escalated' => [
            'title' => 'Late departments for :month',
            'body' => ':count department(s) missed the deadline and are flagged Late: :departments. Forms evaluated by HR still open: :administration.',
        ],
        'evaluation_submitted' => [
            'title' => 'Your evaluation for :month',
            'body' => 'Your monthly evaluation for :month is ready. Please review and acknowledge it.',
        ],
        'evaluation_acknowledgment_due' => [
            'title' => 'Please acknowledge your evaluation',
            'body' => 'Your evaluation for :month is waiting for your acknowledgment.',
        ],
        'evaluation_objection' => [
            'title' => 'Objection to an evaluation',
            'body' => ':employee objected to their evaluation for :month.',
        ],
        'evaluation_responded' => [
            'title' => 'Response to your evaluation comment',
            'body' => 'HR responded to your comment on the evaluation for :month.',
        ],
        'evaluation_responded_evaluator' => [
            'title' => 'HR responded on an evaluation',
            'body' => 'HR responded to the comment of :employee on the evaluation for :month.',
        ],
        'evaluation_reopened' => [
            'title' => 'Evaluation reopened',
            'body' => 'The evaluation of :employee for :month was reopened by HR. Please review and submit it again.',
        ],
    ],
    'period_too_long' => 'A report period may not exceed :days days.',
];
