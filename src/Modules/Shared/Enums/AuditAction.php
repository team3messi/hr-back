<?php

declare(strict_types=1);

namespace Modules\Shared\Enums;

enum AuditAction: string
{
    case Created = 'created';
    case Updated = 'updated';
    case Deleted = 'deleted';
    case Restored = 'restored';
    case LoginSucceeded = 'login_succeeded';
    case LoginFailed = 'login_failed';
    case LoginThrottled = 'login_throttled';
    case Logout = 'logout';
    case PasswordChanged = 'password_changed';
    case PasswordReset = 'password_reset';
    case TemporaryPasswordIssued = 'temporary_password_issued';
    case RolesChanged = 'roles_changed';
    case RolePermissionsChanged = 'role_permissions_changed';
    case DocumentDownloaded = 'document_downloaded';
    case SettingChanged = 'setting_changed';

    // Phase 2
    case ApprovalDecided = 'approval_decided';
    case DelegationCreated = 'delegation_created';
    case DelegationRevoked = 'delegation_revoked';
    case BalanceAdjusted = 'balance_adjusted';
    case LeaveRecorded = 'leave_recorded';
    case LeaveShortened = 'leave_shortened';

    // Phase 10 exports: who exported which list (meta: list, format, filters, row_count; never row values).
    case ExportRequested = 'export.requested';
    case ExportDownloaded = 'export.downloaded';
    // Written by the export job when the file is built (meta: list, format, filters, row_count) or fails (row_count null, error_code).
    case ExportCompleted = 'export.completed';

    // Phase 10 M-6: a renewal / termination decider viewed the employee's salary on the case (meta: case type, employee_id; never the value).
    case SalaryViewed = 'salary_viewed';
}
