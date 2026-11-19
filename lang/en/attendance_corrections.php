<?php

declare(strict_types=1);

return [
    'statuses' => [
        'pending' => 'Pending',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
        'cancelled' => 'Withdrawn',
    ],
    'employee_inactive' => 'This employee is terminated: no corrections can be submitted for them.',
    'date_in_future' => 'A correction cannot be for a future date.',
    'window_passed' => 'The deadline for correcting this day was :deadline. HR can record the punch directly.',
    'not_scheduled' => 'This day is not a scheduled working day for the employee.',
    'next_day_not_night_shift' => 'A next-day check-out is only possible for a night shift.',
    'out_before_in' => 'The check-out must be after the check-in.',
    'time_in_future' => 'This time is still in the future.',
    'outside_shift' => 'This time is more than :hours hours away from the scheduled hours.',
    'leave_overlap' => 'This time is covered by approved leave.',
    'one_per_day' => 'There is already a pending or approved correction for this day.',
    'window_closed' => 'The correction window for this day is closed. HR can record the punch directly.',
    'cancelled_terminated' => 'Cancelled: the employee was terminated.',
    'not_pending' => 'This correction is no longer pending.',
    'superseded' => 'Superseded by fingerprint correction :id',
    'punch_in_future' => 'A punch cannot be in the future.',
    'punch_already_voided' => 'This punch is already voided.',
    'punch_unmatched' => 'This punch is not linked to an employee yet.',
    'range_too_long' => 'The range cannot be longer than :days days.',
];
