<?php

declare(strict_types=1);

/*
 * V32: the labels dictionary (GET labels). One group per code list the API returns; every code has a plain-words
 * phrase. Codes containing dots (permissions, some audit actions) are nested here and served flat ("a.b").
 * A code without a phrase fails tests/Feature/Shared/LabelsDictionaryTest.
 */

return [
    // --- Attendance ---
    'correction_status' => ['pending' => 'Waiting for approval', 'approved' => 'Approved', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled'],
    'day_status' => ['present' => 'Present', 'absent' => 'Absent', 'incomplete' => 'Incomplete punches', 'on_leave' => 'On leave', 'holiday' => 'Holiday', 'weekend' => 'Weekend', 'not_scheduled' => 'Not scheduled'],
    'punch_source' => ['device' => 'Fingerprint device', 'import' => 'Imported file', 'manual' => 'Entered by HR', 'correction' => 'Approved correction'],

    // --- Calendar ---
    'assignment_scope' => ['company' => 'Whole company', 'department' => 'Department', 'employee' => 'Employee'],
    'schedule_source' => ['override' => 'Special schedule', 'employee' => 'Employee schedule', 'department' => 'Department schedule', 'company' => 'Company schedule'],

    // --- Circulars ---
    'circular_scope' => ['department' => 'One department', 'department_heads' => 'Department heads', 'all_employees' => 'All employees', 'departments' => 'Several departments'],

    // --- Clearance ---
    'clearance_item_kind' => [
        'custody_record' => 'Item in custody', 'item_request' => 'Store request', 'leave_request' => 'Leave request',
        'administrative_need' => 'Administrative request', 'fingerprint_correction' => 'Fingerprint correction', 'memo' => 'Memo',
        'schedule_override' => 'Special schedule', 'delegation' => 'Approval delegation', 'evaluation_as_evaluator' => 'Evaluation to complete',
        'manual' => 'Other item',
    ],
    // V46: the performance indicator of an employee.
    'performance_flag' => ['low' => 'Low rating', 'repeated' => 'Repeated low rating'],
    'count_file_format' => ['xlsx' => 'Excel', 'docx' => 'Word', 'pdf' => 'PDF'],
    'email_change_status' => ['applied' => 'Email changed', 'confirmation_sent' => 'Confirmation link sent to the new email'],
    'clearance_item_status' => ['pending' => 'Outstanding', 'done' => 'Settled', 'written_off' => 'Written off', 'not_applicable' => 'Not applicable'],
    'clearance_status' => ['open' => 'In progress', 'complete' => 'Complete', 'reopened' => 'Reopened'],

    // --- Complaints ---
    'complaint_access_action' => [
        'viewed' => 'Opened the complaint', 'filed' => 'Filed the complaint', 'attachment_uploaded' => 'Added an attachment',
        'attachment_downloaded' => 'Downloaded an attachment', 'message_posted' => 'Wrote a message', 'level_raised' => 'Raised the level',
        'forwarded' => 'Forwarded', 'taken' => 'Took over', 'assigned' => 'Assigned', 'escalated' => 'Escalated', 'closed' => 'Closed',
        'disclosed' => 'Shared with someone', 'access_log_viewed' => 'Viewed the access log', 'listed' => 'Seen in a list',
        'attachments_listed' => 'Viewed the attachment list', 'rerouted' => 'Sent to another handler',
        'delegation_granted' => 'Delegation given', 'delegation_revoked' => 'Delegation withdrawn',
    ],
    'complaint_channel' => ['department_manager' => 'Department manager', 'hr' => 'Human resources', 'ceo' => 'Chief executive', 'deputy_ceo' => 'Deputy chief executive'],
    'complaint_event' => [
        'needs_attention' => 'Needs attention', 'complainant_update' => 'Update from the complainant', 'handler_update' => 'Update from the handler',
        'closed' => 'Closed', 'overdue' => 'Overdue', 'disclosed' => 'Shared with you', 'unhandled' => 'Not handled yet',
    ],
    'complaint_level' => ['normal' => 'Normal', 'confidential' => 'Confidential', 'very_confidential' => 'Very confidential', 'ceo_accused' => 'About the chief executive'],
    'complaint_party_type' => ['employee' => 'Employee', 'department' => 'Department'],
    'complaint_status' => ['open' => 'Open', 'in_progress' => 'Being handled', 'closed' => 'Closed'],
    'forced_level_reason' => [
        'none' => 'Not raised', 'complainants_manager' => 'About the complainant\'s manager', 'complainants_department' => 'About the complainant\'s department',
        'administration_hr_staff' => 'About a member of human resources', 'administration_hr_department' => 'About the human resources department',
        'deputy_ceo' => 'About the deputy chief executive', 'ceo' => 'About the chief executive',
    ],
    'message_audience' => ['shared' => 'Visible to the complainant', 'internal' => 'Internal note'],
    'viewer_role' => ['none' => 'No role', 'complainant' => 'Complainant', 'handler' => 'Handler', 'disclosed' => 'Shared with you'],
    'complaint_access_actor' => ['system' => 'The system', 'complainant' => 'Complainant', 'disclosed' => 'Person it was shared with', 'accused' => 'Person complained about', 'assigned_handler' => 'Assigned handler', 'user' => 'Staff member'],

    // --- Contracts ---
    'renewal_status' => ['awaiting_recommendation' => 'Waiting for the HR recommendation', 'awaiting_decision' => 'Waiting for the decision', 'decided' => 'Decided', 'informed' => 'Employee informed', 'cancelled' => 'Cancelled'],

    // --- Correspondence ---
    'correspondence_direction' => ['incoming' => 'Incoming', 'outgoing' => 'Outgoing'],
    'correspondence_status' => ['registered' => 'Registered', 'assigned' => 'Assigned', 'in_progress' => 'Being handled', 'closed' => 'Closed'],

    // --- Custody ---
    'count_frequency' => ['monthly' => 'Every month', 'quarterly' => 'Every three months', 'semiannual' => 'Every six months', 'annual' => 'Every year'],
    'count_status' => ['open' => 'Counting', 'completed' => 'Completed'],
    'custody_condition' => ['new' => 'New', 'used' => 'Used', 'damaged' => 'Damaged'],
    'custody_status' => ['open' => 'In custody', 'returned' => 'Returned', 'written_off' => 'Written off', 'transferred' => 'Transferred'],
    'holder_type' => ['employee' => 'Employee', 'department' => 'Department'],
    'import_dispute_action' => ['close' => 'Close the custody', 'transfer' => 'Transfer to the right holder'],
    'import_dispute_status' => ['pending' => 'Waiting for a decision', 'rejected' => 'Rejected', 'upheld' => 'Accepted'],
    'return_condition' => ['good' => 'Good', 'damaged' => 'Damaged'],

    // --- Dashboard ---
    'dashboard_widget_kind' => ['count' => 'Count', 'value' => 'Single value', 'grouped' => 'Breakdown'],
    'dashboard_group' => ['department' => 'By department', 'employment_type' => 'By employment type'],

    // --- Employees ---
    'employee_status' => ['active' => 'Active', 'terminated' => 'Left the company'],
    'employment_type' => ['permanent' => 'Permanent', 'fixed_term' => 'Fixed-term contract', 'part_time' => 'Part-time', 'trainee' => 'Trainee'],
    'gender' => ['male' => 'Male', 'female' => 'Female'],
    'termination_request_status' => ['pending' => 'Waiting for approval', 'approved' => 'Approved', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled'],

    // --- Exports ---
    'export_error' => ['forbidden' => 'Not allowed', 'invalid_filters' => 'Invalid filters', 'row_limit_exceeded' => 'Too many rows', 'timeout' => 'Took too long', 'internal' => 'Something went wrong'],
    'export_format' => ['xlsx' => 'Excel', 'pdf' => 'PDF', 'json' => 'Data file'],
    'export_list' => [
        'trainings' => 'Trainings',
        'warnings' => 'Warnings',
        'memos' => 'Memos',
        'circulars' => 'Circulars',
        'thank_you_letters' => 'Thank-you letters',
        'fault_reports' => 'Fault reports',
        'administrative_needs' => 'Administrative needs',
        'termination_requests' => 'Termination requests',
        'clearances' => 'Clearances',
        'contract_renewals' => 'Contract renewals',
        'evaluations' => 'Evaluations',
        'store_items' => 'Store items',
        'handovers' => 'Handovers',
        'custody_records' => 'Custody records',
        'custody_returns' => 'Custody returns',
        'inventory_counts' => 'Inventory counts',
        'holidays' => 'Holidays',
        'departments' => 'Departments',
        'employees' => 'Employees', 'attendance_daily' => 'Daily attendance', 'attendance_monthly' => 'Monthly attendance',
        'leave_requests' => 'Leave requests', 'leave_balances' => 'Leave balances', 'contracts' => 'Contracts', 'requests' => 'Requests',
        'item_requests' => 'Store requests', 'custody_employee' => 'Employee custody', 'custody_department' => 'Department custody',
        'evaluation_summaries' => 'Evaluation summaries', 'department_reports' => 'Department reports',
        'circular_acknowledgments' => 'Circular acknowledgments', 'report_attendance_monthly' => 'Monthly attendance report',
        'report_lateness' => 'Lateness report', 'report_leave_balances' => 'Leave balances report',
        'report_contracts_ending' => 'Contracts ending soon', 'report_custody' => 'Custody report', 'report_headcount' => 'Headcount report',
        'report_requests' => 'Requests report', 'report_evaluation_completion' => 'Evaluation completion report',
        'report_complaint_counts' => 'Complaint counts', 'correspondence' => 'Correspondence register', 'store_workbook' => 'Store workbook',
        'room_inventory' => 'Room inventory', 'report_period' => 'Employee or team period report',
    ],
    'export_status' => ['queued' => 'Waiting', 'running' => 'Being prepared', 'done' => 'Ready', 'failed' => 'Failed', 'expired' => 'Expired'],
    'export_kind' => ['report' => 'Report', 'list' => 'List', 'workbook' => 'Workbook'],

    // --- Identity ---
    'password_reset_request_kind' => ['reset' => 'Password reset', 'first_email' => 'First sign-in e-mail'],
    'password_reset_request_status' => ['pending' => 'Waiting for approval', 'approved' => 'Approved', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled'],

    // --- Leave ---
    'balance_mode' => ['accrual_monthly' => 'Earned every month', 'annual_grant' => 'Given once a year', 'monthly_quota' => 'Monthly allowance', 'none' => 'No balance'],
    'day_part' => ['full' => 'Full day', 'hours' => 'Hours'],
    'leave_counting' => ['working_days' => 'Working days', 'calendar_days' => 'Calendar days'],
    'leave_request_status' => ['pending' => 'Waiting for approval', 'approved' => 'Approved', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled', 'completed' => 'Taken'],
    'leave_unit' => ['days' => 'Days', 'minutes' => 'Minutes'],
    'ledger_kind' => [
        'opening' => 'Opening balance', 'accrual' => 'Monthly earning', 'grant' => 'Yearly grant', 'carry_over' => 'Carried over',
        'carry_over_forfeit' => 'Lost at year end', 'adjustment' => 'Adjustment by HR', 'correction_refund' => 'Days given back', 'payout' => 'Paid out',
    ],
    'year_end_choice' => ['carry_over' => 'Carry over to next year', 'payout' => 'Payout'],
    'payout_status' => ['pending' => 'Waiting for a decision', 'approved' => 'Approved', 'rejected' => 'Rejected (carried over)'],
    'balance_history_type' => ['ledger' => 'Balance change', 'consumed' => 'Leave taken'],

    // --- Letters ---
    'letter_kind' => [
        'thank_you' => 'Thank-you letter', 'warning_note' => 'Note', 'warning' => 'Warning', 'final_warning' => 'Final warning',
        'contract_renewal' => 'Contract renewal letter', 'contract_non_renewal' => 'Contract non-renewal letter',
    ],
    'thank_you_status' => ['draft' => 'Draft', 'issued' => 'Issued', 'cancelled' => 'Cancelled'],
    'warning_decision' => ['approved' => 'Approved', 'rejected' => 'Rejected'],
    'warning_level' => ['note' => 'Note', 'warning' => 'Warning', 'final_warning' => 'Final warning'],
    'warning_source' => ['manager' => 'Department manager', 'hr' => 'Human resources'],
    'warning_status' => [
        'recommended' => 'Recommended by the manager', 'recorded' => 'Recorded', 'awaiting_proposal' => 'Waiting for the HR proposal',
        'proposed' => 'Waiting for the decision', 'approved' => 'Approved', 'rejected' => 'Rejected', 'informed' => 'Employee informed',
        'dismissed' => 'Dismissed', 'under_review' => 'Under review',
    ],

    // --- Memos ---
    'issue_status' => ['open' => 'Open', 'in_progress' => 'Being handled', 'resolved' => 'Resolved', 'closed' => 'Closed'],
    'memo_status' => ['pending' => 'Waiting for approval', 'converted' => 'Turned into a request', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled'],
    'memo_type' => ['leave' => 'Leave', 'problem' => 'Problem'],

    // --- Performance ---
    'period_type' => ['monthly' => 'Monthly', 'weekly' => 'Weekly', 'custom' => 'Custom period'],
    'evaluation_status' => ['draft' => 'Not submitted yet', 'submitted' => 'Submitted', 'acknowledged' => 'Seen by the employee', 'excluded' => 'Not evaluated this month'],
    'evaluator_type' => ['administration' => 'Human resources', 'manager' => 'Department manager'],

    // --- Recruitment ---
    'candidate_note_kind' => ['interview' => 'Interview note', 'general' => 'General note'],
    'candidate_source' => ['referral' => 'Recommended by someone', 'advert' => 'Job advert', 'other' => 'Other'],
    'candidate_stage' => ['new' => 'New', 'interview' => 'Interview', 'accepted' => 'Accepted', 'rejected' => 'Not accepted'],
    'rejection_reason' => [
        'qualifications' => 'Qualifications', 'experience' => 'Experience', 'salary_expectation' => 'Salary expectation',
        'position_filled' => 'Position already filled', 'withdrew' => 'Candidate withdrew', 'other' => 'Other',
    ],

    // --- Requests ---
    'administrative_need_status' => ['pending' => 'Waiting for approval', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled', 'completed' => 'Done'],
    'fault_status' => ['open' => 'Open', 'in_progress' => 'Being fixed', 'resolved' => 'Fixed', 'closed_not_fault' => 'Closed: not a fault'],
    'feed_scope' => ['mine' => 'My requests', 'team' => 'My team', 'awaiting_me' => 'Waiting for me'],
    'feed_type' => [
        'leave_request' => 'Leave', 'administrative_need' => 'Administrative request', 'fingerprint_correction' => 'Fingerprint correction',
        'item_request' => 'Store request', 'memo' => 'Memo', 'fault_report' => 'Fault report',
    ],
    'request_history_type' => [
        'leave' => 'Leave', 'hourly_leave' => 'Hourly leave', 'administrative_need' => 'Administrative request', 'item_request' => 'Store request',
        'fingerprint_correction' => 'Fingerprint correction', 'memo' => 'Memo', 'fault_report' => 'Fault report',
    ],

    // --- Audit log ---
    'audit_action' => [
        'created' => 'Created', 'updated' => 'Changed', 'deleted' => 'Deleted', 'restored' => 'Restored',
        'login_succeeded' => 'Signed in', 'login_failed' => 'Failed sign-in', 'login_throttled' => 'Sign-in blocked for a while', 'logout' => 'Signed out',
        'password_changed' => 'Password changed', 'password_reset' => 'Password reset', 'temporary_password_issued' => 'Temporary password given',
        'roles_changed' => 'Roles changed', 'role_permissions_changed' => 'Role permissions changed', 'page_viewed' => 'Viewed a page', 'document_downloaded' => 'Document downloaded',
        'setting_changed' => 'Setting changed', 'approval_decided' => 'Approval decided', 'delegation_created' => 'Delegation given',
        'delegation_revoked' => 'Delegation withdrawn', 'balance_adjusted' => 'Balance adjusted', 'leave_recorded' => 'Leave recorded by HR',
        'leave_shortened' => 'Leave shortened', 'salary_viewed' => 'Salary viewed',
        'export' => ['requested' => 'Export requested', 'downloaded' => 'Export downloaded', 'completed' => 'Export finished'],
        'hr_import' => ['uploaded' => 'HR import file uploaded', 'applied' => 'HR import applied'],
        'store_import' => ['uploaded' => 'Store file uploaded', 'choices_saved' => 'Import choices saved', 'applied' => 'Store file applied'],
        'custody_import' => ['disputed' => 'Imported custody disputed', 'dispute_rejected' => 'Custody dispute rejected', 'dispute_upheld' => 'Custody dispute accepted'],
        'correspondence' => [
            'registered' => 'Letter registered', 'assigned' => 'Letter assigned', 'unassigned' => 'Letter unassigned',
            'status_changed' => 'Letter status changed', 'reopened' => 'Letter reopened', 'attachment_added' => 'Letter attachment added',
            'comment_added' => 'Letter comment added',
        ],
        'candidate' => [
            'stage_changed' => 'Candidate stage changed', 'note_added' => 'Candidate note added', 'cv_uploaded' => 'Candidate CV uploaded',
            'converted' => 'Candidate hired', 'purged' => 'Candidate data removed',
        ],
        'training' => ['submitted' => 'Training submitted', 'approved' => 'Training approved', 'rejected' => 'Training rejected', 'withdrawn' => 'Training withdrawn'],
    ],

    // --- Store ---
    'handover_kind' => ['store' => 'From the store', 'registration' => 'Registered in place'],
    'item_request_status' => [
        'pending' => 'Waiting for approval', 'approved' => 'Approved', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled',
        'partially_handed_over' => 'Partly handed over', 'handed_over' => 'Handed over', 'closed' => 'Closed',
    ],
    'recipient_type' => ['employee' => 'Employee', 'department' => 'Department'],
    'stock_movement_type' => [
        'receipt' => 'Received into the store', 'handover' => 'Handed over', 'return' => 'Returned to the store',
        'adjustment_in' => 'Stock added after a count', 'adjustment_out' => 'Stock removed after a count', 'write_off' => 'Written off',
    ],
    'hr_import_choice' => ['skip' => 'Skip this row', 'update' => 'Update the existing employee'],
    'hr_import_kind' => ['employees' => 'Employees', 'opening-balances' => 'Opening leave balances', 'contracts' => 'Current contracts'],
    'hr_import_row_status' => ['ok' => 'Ready', 'error' => 'Has an error', 'needs_choice' => 'Needs your choice', 'skipped' => 'Skipped'],
    'hr_import_status' => ['processing' => 'Being read', 'preview_ready' => 'Ready to review', 'applied' => 'Applied', 'failed' => 'Failed', 'expired' => 'Expired'],
    'store_import_row_status' => ['ok' => 'Ready', 'skipped' => 'Skipped', 'error' => 'Has an error', 'warning' => 'Check this row', 'needs_choice' => 'Needs your choice'],
    'store_import_sheet' => ['items' => 'Items', 'handovers' => 'Handovers'],
    'store_import_status' => ['processing' => 'Being read', 'preview_ready' => 'Ready to review', 'applied' => 'Applied', 'failed' => 'Failed', 'expired' => 'Expired'],
    'store_import_template' => ['store' => 'Store workbook', 'rooms' => 'Room inventory forms'],
    'store_import_row_kind' => ['room' => 'Room details', 'line' => 'Item line'],
    'store_item_kind' => ['consumable' => 'Used up', 'returnable' => 'To be returned'],
    'store_item_availability' => ['available' => 'Available', 'out_of_stock' => 'Out of stock'],
    'store_unit' => ['piece' => 'Piece', 'box' => 'Box', 'pack' => 'Pack', 'ream' => 'Ream of paper', 'set' => 'Set', 'kg' => 'Kilogram', 'litre' => 'Litre', 'metre' => 'Metre'],
    'store_unit_status' => ['in_stock' => 'In the store', 'in_custody' => 'In custody', 'written_off' => 'Written off'],

    // --- Training ---
    'training_status' => ['under_review' => 'Under review', 'approved' => 'Approved', 'rejected' => 'Rejected', 'withdrawn' => 'Withdrawn'],

    // --- Workflow ---
    'acting_as' => ['assignee' => 'Assigned approver', 'delegate' => 'Delegated approver', 'role' => 'By role'],
    'approval_event_type' => [
        'submitted' => 'Submitted', 'submitted_on_behalf' => 'Submitted on behalf of the employee', 'assigned' => 'Assigned',
        'rerouted' => 'Sent to another approver', 'reminded' => 'Reminder sent', 'escalated' => 'Escalated', 'approved' => 'Approved',
        'rejected' => 'Rejected', 'skipped' => 'Step skipped', 'cancelled' => 'Cancelled', 'shortened' => 'Shortened',
        'completed' => 'Completed', 'refunded' => 'Days given back',
    ],
    'approver_kind' => ['department_manager' => 'Department manager', 'role' => 'A role'],
    'instance_status' => ['pending' => 'In progress', 'approved' => 'Approved', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled', 'completed' => 'Completed'],
    'request_type' => ['leave' => 'Leave', 'administrative_need' => 'Administrative request', 'fingerprint_correction' => 'Fingerprint correction', 'store_item' => 'Store request', 'memo' => 'Memo'],
    'step_status' => ['waiting' => 'Not reached yet', 'pending' => 'Waiting for a decision', 'approved' => 'Approved', 'rejected' => 'Rejected', 'skipped' => 'Skipped'],

    // --- Accounts: roles, permissions (nested by module) and modules (the permission prefix) ---
    'roles' => [
        'employee' => 'Employee', 'hr' => 'Human resources', 'ceo' => 'Chief executive', 'deputy_ceo' => 'Deputy chief executive',
        'system_admin' => 'System administrator', 'storekeeper' => 'Storekeeper',
    ],
    'permissions' => [
        'employees' => [
            'view_all' => 'View all employee profiles',
            'manage' => 'Create, edit and terminate employees',
            'view_financial' => 'View financial data',
        ],
        'accounts' => [
            'manage' => 'Manage employee accounts and passwords',
        ],
        'roles' => [
            'manage' => 'Manage roles and permissions',
            'grant_storekeeper' => 'Grant or remove the storekeeper role',
        ],
        'organization' => [
            'manage' => 'Manage departments and job titles',
        ],
        'contracts' => [
            'view_all' => 'View all contracts',
            'manage' => 'Create and edit contracts',
            'renewals' => [
                'manage' => 'Prepare contract renewals',
                'decide' => 'Decide contract renewals',
            ],
        ],
        'documents' => [
            'view_all' => 'View all employee documents',
            'manage' => 'Upload and delete employee documents',
        ],
        'document_types' => [
            'manage' => 'Manage document types',
        ],
        'schedules' => [
            'view_all' => 'View all work schedules',
            'manage' => 'Manage schedules, overrides and holidays',
        ],
        'settings' => [
            'manage' => 'Edit system settings',
        ],
        'audit' => [
            'view' => 'View the audit log',
        ],
        'leave_types' => [
            'manage' => 'Manage leave types',
        ],
        'leave' => [
            'view_all' => 'See all leave',
            'record_any_date' => 'Record leave on any date',
        ],
        'leave_balances' => [
            'manage' => 'Adjust leave balances',
        ],
        'approval_chains' => [
            'manage' => 'Manage approval steps',
        ],
        'delegations' => [
            'manage' => 'Manage approval delegations',
        ],
        'requests' => [
            'view_all' => 'See all requests',
        ],
        'fault_reports' => [
            'manage' => 'Handle fault reports',
        ],
        'attendance' => [
            'view_all' => 'See all attendance',
            'manage' => 'Manage attendance',
            'devices' => 'Manage fingerprint devices',
        ],
        'hr_imports' => [
            'manage' => 'Import employees, opening balances and contracts',
        ],
        'store' => [
            'manage_catalog' => 'Manage store categories and items',
            'receive_stock' => 'Record stock received',
            'handover' => 'Hand over items and record returns',
            'adjust_stock' => 'Adjust stock (with a reason)',
            'view_all' => 'View all store data and quantities',
            'import' => 'Import the store workbook',
        ],
        'custody' => [
            'view_all' => 'View all custody',
            'manage' => 'Manage custody returns and transfers',
            'write_off' => 'Write off items and custody',
            'import_disputes' => [
                'decide' => 'Decide custody disputes',
            ],
        ],
        'inventory' => [
            'manage' => 'Manage inventory count schedules and reviews',
            'conduct' => 'Conduct inventory counts',
        ],
        'evaluations' => [
            'view_all' => 'See all evaluations',
            'respond' => 'Answer evaluation comments',
        ],
        'performance' => [
            'manage' => 'Manage monthly evaluations',
            'monitor' => 'Follow evaluation progress',
        ],
        'department_reports' => [
            'view_all' => 'See all department reports',
        ],
        'letters' => [
            'templates' => [
                'manage' => 'Manage letter templates',
            ],
        ],
        'thank_you' => [
            'draft' => 'Write thank-you letters',
            'approve' => 'Approve thank-you letters',
        ],
        'warnings' => [
            'manage' => 'Manage warnings',
            'decide' => 'Decide warnings',
        ],
        'circulars' => [
            'publish_org' => 'Send circulars to the whole company',
            'view_all' => 'See all circulars',
        ],
        'memos' => [
            'view_all' => 'See all memos',
        ],
        'issues' => [
            'manage' => 'Handle reported problems',
        ],
        'clearance' => [
            'manage' => 'Manage end-of-service clearance',
        ],
        'correspondence' => [
            'manage' => 'Manage incoming and outgoing letters',
        ],
        'recruitment' => [
            'manage' => 'Manage job candidates',
        ],
        'training' => [
            'manage' => 'Manage trainings',
        ],
    ],
    'modules' => [
        'employees' => 'Employees', 'accounts' => 'Accounts', 'roles' => 'Roles', 'organization' => 'Organization', 'contracts' => 'Contracts',
        'documents' => 'Documents', 'document_types' => 'Document types', 'schedules' => 'Work schedules', 'settings' => 'Settings',
        'audit' => 'Audit log', 'leave_types' => 'Leave types', 'leave' => 'Leave', 'leave_balances' => 'Leave balances',
        'approval_chains' => 'Approval steps', 'delegations' => 'Delegations', 'requests' => 'Requests', 'fault_reports' => 'Fault reports',
        'attendance' => 'Attendance', 'store' => 'Store', 'custody' => 'Custody', 'inventory' => 'Inventory counts', 'evaluations' => 'Evaluations',
        'performance' => 'Performance', 'department_reports' => 'Department reports', 'letters' => 'Letters', 'thank_you' => 'Thank-you letters',
        'warnings' => 'Warnings', 'circulars' => 'Circulars', 'memos' => 'Memos', 'issues' => 'Reported problems', 'clearance' => 'Clearance',
        'correspondence' => 'Correspondence', 'recruitment' => 'Recruitment', 'training' => 'Training', 'hr_imports' => 'HR imports',
    ],
];
