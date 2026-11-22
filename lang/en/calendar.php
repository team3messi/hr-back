<?php

declare(strict_types=1);

return [
    'override_withdrawn_terminated' => 'The requester left the company.',
    'override_changes_pending' => 'An edit of this override is waiting for approval.',
    'override_deletion_pending' => 'A deletion of this override is waiting for approval.',
    'override_not_pending' => 'This override is not waiting for approval.',
    'weekend_hours' => 'Working hours cannot be placed on a weekend day.',
    'shift_times' => 'The end time must be after the start time.',
    'night_shift_times' => 'For a night shift, the end time (next day) must be before the start time.',
    'schedule_in_use' => 'This schedule is used by an assignment or an override and cannot be deleted.',
    'schedule_inactive' => 'This schedule is inactive and cannot be used.',
    'department_required' => 'A department is required for a department assignment.',
    'department_not_allowed' => 'A department can only be set for a department assignment.',
    'employee_required' => 'An employee is required for an employee assignment.',
    'employee_not_allowed' => 'An employee can only be set for an employee assignment.',
    'effective_to_before_from' => 'The end date must be on or after the start date.',
    'assignment_overlap' => 'Another assignment for the same target overlaps this period.',
    'ends_before_starts' => 'The end date must be on or after the start date.',
    'override_targets_required' => 'Choose at least one department or employee, or apply the override to everyone.',
    'override_targets_not_allowed' => 'An override that applies to everyone cannot have department or employee targets.',
    'yearly_holiday_too_long' => 'A holiday that repeats every year can be at most :days days long.',
    'night_shift_overlap' => 'This night shift ends after the next day\'s hours start.',
    'effective_from_required' => 'Choose the date from which the new hours apply.',
    'effective_from_without_days' => 'The effective date can only be sent together with the hours (days).',
    'version_in_past' => 'This schedule is already in use: new hours can only apply from today or a later date.',
    'weekend_has_hours' => 'These active schedules have working hours on a new weekend day. Change their hours first:',
    'weekend_schedule_item' => ':name (:id)',
    'range_too_long' => 'The range cannot be longer than :days days.',
    'no_working_day' => 'The work calendar has no working day in this period. Check the weekend setting and holidays.',
];
