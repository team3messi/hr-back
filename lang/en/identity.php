<?php

return [
    'account_already_exists' => 'This employee already has a login account.',
    'account_disabled' => 'This account is disabled.',
    'password_change_required' => 'You must change your temporary password before continuing.',
    'login_failed' => 'The login details are incorrect.',
    'login_throttled' => 'Too many failed login attempts. Try again in :seconds seconds.',
    'logged_out' => 'Logged out.',
    'password_changed' => 'Your password has been changed.',
    'reset_link_sent' => 'If an active account with this email exists, a password reset link has been sent to it.',
    'reset_token_invalid' => 'This password reset link is invalid or has expired.',
    'password_reset' => 'Your password has been reset. You can now log in.',
    'refresh_invalid' => 'Your session has expired. Please log in again.',
    'employee_role_required' => 'An account linked to an employee must keep the employee role.',
    'employee_role_not_allowed' => 'The employee role is only for accounts linked to an employee.',
    'last_system_admin' => 'The last active system administrator cannot lose the system administrator role.',
    'system_admin_needs_roles_manage' => 'The system administrator role must keep the role management permission.',

    'roles' => [
        'employee' => 'Employee',
        'hr' => 'Human Resources',
        'administration' => 'Administration',
        'ceo' => 'CEO',
        'deputy_ceo' => 'Deputy CEO',
        'auditor' => 'Auditor',
        'system_admin' => 'System Administrator',
        'owner' => 'Owner',
    ],

    'permissions' => [
        'employees' => [
            'view_all' => 'View all employee profiles',
            'manage' => 'Create, edit and terminate employees',
            'view_financial' => 'View financial data',
        ],
        'accounts' => ['manage' => 'Manage employee accounts and passwords'],
        'roles' => ['manage' => 'Manage roles and permissions'],
        'organization' => ['manage' => 'Manage departments and job titles'],
        'contracts' => [
            'view_all' => 'View all contracts',
            'manage' => 'Create and edit contracts',
        ],
        'documents' => [
            'view_all' => 'View all employee documents',
            'manage' => 'Upload and delete employee documents',
        ],
        'document_types' => ['manage' => 'Manage document types'],
        'schedules' => [
            'view_all' => 'View all work schedules',
            'manage' => 'Manage schedules, overrides and holidays',
        ],
        'settings' => ['manage' => 'Edit system settings'],
        'audit' => ['view' => 'View the audit log'],
    ],
];
