<?php

declare(strict_types=1);

return [
    'employment_types' => [
        'permanent' => 'permanent employees',
        'fixed_term' => 'fixed-term employees',
        'part_time' => 'part-time employees',
        'trainee' => 'trainees',
    ],

    // Leave types
    'system_type_locked' => 'This cannot be changed on a system leave type.',
    'rule_balance_mode_minutes' => 'Hourly (minutes) leave must use a monthly quota or no balance.',
    'rule_counting_minutes' => 'Hourly (minutes) leave always counts working days.',
    'rule_required_for_minutes' => 'Required for hourly (minutes) leave.',
    'rule_minutes_step' => 'The minimum and maximum minutes must be multiples of the step.',
    'rule_min_over_max' => 'The minimum cannot be more than the maximum.',
    'rule_days_only' => 'Only allowed for leave counted in days.',
    'rule_quota_minutes_only' => 'A monthly quota is only for hourly (minutes) leave.',
    'rule_minutes_only' => 'Only allowed for hourly (minutes) leave.',
    'rule_fixed_and_max' => 'Use either a fixed length or a maximum per request, not both.',
    'rule_carry_over_accrual_only' => 'Carry-over is only for leave with monthly accrual.',
    'rule_restricted_document_type' => 'Restricted (medical) attachments cannot be filed under a document type that managers can see.',
    'half_day_removed' => 'Half days are no longer available: leave is taken in whole days, or in hours as hourly leave.',
    'no_balance_type' => 'This leave type has no balance.',

    // Eligibility
    'not_eligible' => ':type is not available for :employment_type.',
    'gender_only' => ':type is not available for this employee.',
    'type_inactive' => 'This leave type is not active.',
    'employee_inactive' => 'The employee is not active.',

    // Balances
    'opening_not_allowed' => 'An opening balance is only possible for annual or sick-type leave.',
    'opening_exists' => 'An opening balance for :year already exists. Use an adjustment instead.',
    'adjustment_not_allowed' => 'Adjustments are only possible for annual or sick-type leave.',
    'adjustment_negative' => 'This adjustment would make the balance negative (available: :available).',
    'before_hire_date' => 'The date cannot be before the hire date (:date).',

    // Counting and rules
    'ends_before_starts' => 'The end date cannot be before the start date.',
    'range_too_long' => 'A request can cover at most :days days.',
    'no_working_days' => 'The selected dates contain no working days for this employee.',
    'hourly_single_date' => 'Hourly leave must be on a single date.',
    'time_required' => 'Enter a time as HH:MM.',
    'not_scheduled' => 'The employee has no working hours on this date.',
    'outside_shift' => 'The leave must be inside the working hours (:from–:to).',
    'minutes_step' => 'Use steps of :step minutes.',
    'minutes_too_short' => 'Hourly leave must be at least :minutes minutes.',
    'minutes_too_long' => 'Hourly leave can be at most :minutes minutes.',
    'fixed_length' => 'This leave must be exactly :days days.',
    'too_long' => 'This leave can be at most :days days per request.',
    'notice_required' => 'This leave must be requested :days working day(s) ahead (from :date).',
    'too_late' => 'This leave must be submitted within :days working days after it ends.',
    'same_day_only' => 'This leave can only be requested for today.',
    'start_after_today' => 'This leave must start after today.',
    'overlap' => 'The employee already has leave on :date.',

    // Requests (wave B)
    'generic_type' => 'Leave', // H-17: a restricted type as shown to managers
    'shorten_past_needs_second_person' => 'You can only remove days from today (:today) on. Refunding days already past needs a second person.',
    'statuses' => [
        'pending' => 'Pending',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
        'cancelled' => 'Cancelled',
        'completed' => 'Completed',
    ],
    'insufficient_balance' => 'The balance is not sufficient for this leave.',
    'attachment_required_at_submission' => 'A supporting document is required for this leave.',
    'attachment_missing_for_approval' => 'The required supporting document (e.g. medical report) must be attached before final approval.',
    'overlap_concurrent' => 'The employee already has leave on one of these days.',
    'not_pending' => 'This request is no longer pending.',
    'not_cancellable' => 'This request can no longer be cancelled.',
    'cancel_approved_only' => 'Only approved leave can be cancelled; withdraw a pending request instead.',
    'cancel_after_start' => 'Leave can only be cancelled before its first day. HR can shorten it.',
    'shorten_approved_only' => 'Only approved leave can be shortened.',
    'shorten_hourly' => 'Hourly leave cannot be shortened.',
    'shorten_range' => 'The new end date must be between :start and the day before :end.',
    'attachment_closed' => 'Attachments can only be added to pending or approved requests.',
    'cancelled_terminated' => 'Cancelled automatically: the employee was terminated.',
    'calendar_range' => 'The calendar can show at most :days days.',
    'year_end' => [
        'not_closed_type' => 'This leave type is not closed at year end.',
        'window_closed' => 'Carry over or payout is chosen in December only (from :date to the end of the year).',
        'not_pending' => 'This payout is not waiting for a decision.',
    ],
];
