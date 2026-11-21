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

    'owner_only_roles' => 'Only the owner can grant or remove the CEO and owner roles.',
    'no_self_protected_roles' => 'You cannot give yourself the HR, administration, CEO, deputy CEO or owner role.',
    'roles_outside_your_right' => 'You may only change the roles your right covers.',
    'complaints_escalation_user_role' => 'The escalation director must be an active user with the HR or administration role.',

    'account_employee_terminated' => 'This account belongs to a terminated employee and cannot be activated.',
    'cannot_change_own_status' => 'You cannot close or change your own account (including by terminating your own employee record).',
    'last_owner_deactivate' => 'The last active owner cannot be deactivated.',
    'protected_account_owner_only' => 'Only an active owner can close the account of the CEO or an owner.',
    'last_system_admin_deactivate' => 'The last active system administrator cannot be deactivated.',
    'notifications' => [
        'account_deactivated' => [
            'title' => 'Sensitive account deactivated',
            'body' => ':actor deactivated the account of :user (roles: :roles).',
        ],
        'account_activated' => [
            'title' => 'Sensitive account activated',
            'body' => ':actor activated the account of :user (roles: :roles).',
        ],
        'protected_roles_changed' => [
            'title' => 'Sensitive role change',
            'body' => ':actor changed the roles of :user. Added: :added. Removed: :removed.',
        ],
    ],

    'roles' => [
        'employee' => 'Employee',
        'hr' => 'Human Resources',
        'administration' => 'Administration',
        'ceo' => 'CEO',
        'deputy_ceo' => 'Deputy CEO',
        'auditor' => 'Auditor',
        'system_admin' => 'System Administrator',
        'owner' => 'Owner',
        'storekeeper' => 'Storekeeper',
    ],

    'permissions' => [
        'employees' => [
            'view_all' => 'View all employee profiles',
            'manage' => 'Create, edit and terminate employees',
            'view_financial' => 'View financial data',
        ],
        'accounts' => ['manage' => 'Manage employee accounts and passwords'],
        'roles' => ['manage' => 'Manage roles and permissions', 'grant_storekeeper' => 'Grant or remove the storekeeper role'],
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
        'store' => [
            'manage_catalog' => 'Manage store categories and items',
            'receive_stock' => 'Record stock received',
            'handover' => 'Hand over items and record returns',
            'adjust_stock' => 'Adjust stock (with a reason)',
            'view_all' => 'View all store data and quantities',
        ],
        'custody' => [
            'view_all' => 'View all custody',
            'manage' => 'Manage custody returns and transfers',
            'write_off' => 'Write off items and custody',
        ],
        'inventory' => ['manage' => 'Manage inventory count schedules and reviews'],
    ],
];
