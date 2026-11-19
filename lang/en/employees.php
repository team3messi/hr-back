<?php

return [
    'department_inactive' => 'The department must be active.',
    'job_title_inactive' => 'The job title must be active.',
    'effective_date_before_hire' => 'The effective date cannot be before the hire date (:date).',
    'effective_date_before_current' => 'The effective date cannot be before the start of the current position (:date).',
    'already_terminated' => 'This employee is already terminated.',
    'manages_departments' => 'This employee manages these departments: :departments. Assign a new manager first.',
    'terminated_at_too_early' => 'The termination date cannot be before :date.',
    'no_employee_record' => 'Your account has no employee record.',
    'no_photo' => 'This employee has no photo.',
    'no_contract_file' => 'This contract has no file.',
    'contract_end_required' => 'An end date is required for fixed-term and trainee contracts.',
    'contract_end_before_start' => 'The end date cannot be before the start date.',
    'contract_overlap' => 'This contract overlaps another contract of the same employee (:start to :end).',
    'hire_date_after_history' => 'The hire date cannot be after :date (end of the first position in the job history).',
    'hire_date_after_termination' => 'The hire date cannot be after the termination date (:date).',
    'not_terminated' => 'Only a terminated employee\'s termination date and reason can be corrected. Use the terminate action instead.',
    'effective_date_not_started' => 'The employee has not started yet: the change corrects the first position. Leave the effective date empty or use the hire date (:date).',
];
