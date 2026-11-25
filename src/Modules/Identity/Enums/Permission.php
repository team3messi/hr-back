<?php

declare(strict_types=1);

namespace Modules\Identity\Enums;

/**
 * Permissions that can be toggled per role from the admin panel (system_admin).
 *
 * "Own record" and "department manager" access are NOT permissions: they are derived
 * automatically in Policies (an employee always sees their own file; a department
 * manager always sees their subtree's non-financial data).
 */
enum Permission: string
{
    case EmployeesViewAll = 'employees.view_all';
    case EmployeesManage = 'employees.manage';
    case EmployeesViewFinancial = 'employees.view_financial';
    case AccountsManage = 'accounts.manage';
    case RolesManage = 'roles.manage';
    case OrganizationManage = 'organization.manage';
    case ContractsViewAll = 'contracts.view_all';
    case ContractsManage = 'contracts.manage';
    case DocumentsViewAll = 'documents.view_all';
    case DocumentsManage = 'documents.manage';
    case DocumentTypesManage = 'document_types.manage';
    case SchedulesViewAll = 'schedules.view_all';
    case SchedulesManage = 'schedules.manage';
    case SettingsManage = 'settings.manage';
    case AuditView = 'audit.view';

    // E12
    case LeaveTypesManage = 'leave_types.manage';
    case LeaveViewAll = 'leave.view_all';
    case LeaveBalancesManage = 'leave_balances.manage';
    case LeaveRecordAnyDate = 'leave.record_any_date';
    case ApprovalChainsManage = 'approval_chains.manage';
    case DelegationsManage = 'delegations.manage';
    case RequestsViewAll = 'requests.view_all';
    case FaultReportsManage = 'fault_reports.manage';

    // T6
    case AttendanceViewAll = 'attendance.view_all';
    case AttendanceManage = 'attendance.manage';
    case AttendanceDevices = 'attendance.devices';

    // K11
    case StoreManageCatalog = 'store.manage_catalog';
    case StoreReceiveStock = 'store.receive_stock';
    case StoreHandover = 'store.handover';
    case StoreAdjustStock = 'store.adjust_stock';
    case StoreViewAll = 'store.view_all';
    case CustodyViewAll = 'custody.view_all';
    case CustodyManage = 'custody.manage';
    case CustodyWriteOff = 'custody.write_off';
    case InventoryManage = 'inventory.manage';
    // V38: open, fill and submit an inventory count of any room or department (not sensitive).
    case InventoryConduct = 'inventory.conduct';
    case RolesGrantStorekeeper = 'roles.grant_storekeeper';

    // M3, M5, M7
    case EvaluationsViewAll = 'evaluations.view_all';
    case EvaluationsRespond = 'evaluations.respond';
    case PerformanceManage = 'performance.manage';
    case PerformanceMonitor = 'performance.monitor';
    case DepartmentReportsViewAll = 'department_reports.view_all';

    // G1–G6
    case LetterTemplatesManage = 'letters.templates.manage';
    case ThankYouDraft = 'thank_you.draft';
    case ThankYouApprove = 'thank_you.approve';
    case WarningsManage = 'warnings.manage';
    case WarningsDecide = 'warnings.decide';
    case ContractRenewalsManage = 'contracts.renewals.manage';
    case ContractRenewalsDecide = 'contracts.renewals.decide';
    case CircularsPublishOrg = 'circulars.publish_org';
    case CircularsViewAll = 'circulars.view_all';
    case MemosViewAll = 'memos.view_all';
    case IssuesManage = 'issues.manage';
    // Custody clearance and the clearance certificate (HR; never one's own).
    case ClearanceManage = 'clearance.manage';
    // Store workbook import (owner 2026-11-23): import the store workbook; decide disputes of imported custody.
    case StoreImport = 'store.import';
    case CustodyImportDisputesDecide = 'custody.import_disputes.decide';
    // CO1: register, edit, assign and reopen correspondence (HR; CO1).
    case CorrespondenceManage = 'correspondence.manage';
    // Recruitment: candidates, stages, notes, CVs and conversion (HR).
    case RecruitmentManage = 'recruitment.manage';
    // Training: verify, approve or reject trainings; add one for an employee (HR).
    case TrainingManage = 'training.manage';
    // HR go-live imports: employees (and their accounts), opening leave balances, current contracts and salaries.
    case HrImportsManage = 'hr_imports.manage';

    /** V8: permission names (or `prefix.*` families) only an active CEO may add or remove from a role. */
    public const array SENSITIVE = [
        'employees.view_all', 'employees.view_financial', 'employees.manage', 'accounts.manage', 'roles.manage',
        'audit.view', 'evaluations.*', 'performance.*', 'department_reports.view_all', 'warnings.*', 'thank_you.*',
        'letters.templates.manage', 'contracts.*', 'documents.view_all', 'leave.view_all', 'requests.view_all',
        'memos.view_all', 'circulars.view_all',
        // V21: they reroute or forge decisions and data.
        'approval_chains.manage', 'attendance.manage', 'leave.record_any_date', 'delegations.manage',
        // H-09 re-verification: the right to grant storekeeper is itself a role-granting power.
        'roles.grant_storekeeper',
        // Security audit H-03 (G-05, G-07): register fingerprint devices; create department heads.
        'attendance.devices', 'organization.manage',
        // Closing a former employee's obligations and issuing the clearance certificate.
        'clearance.manage',
        // Store workbook import: bulk stock and custody in other people's names; deciding their disputes.
        'store.import', 'custody.import_disputes.decide',
        // Correspondence, incl. confidential letters.
        'correspondence.manage',
        // Candidates' personal data.
        'recruitment.manage',
        // Every employee's training records and certificate files; approving writes into their employee files.
        'training.manage',
        // HR go-live imports: create employees, accounts, balances and salaries in bulk.
        'hr_imports.manage',
    ];

    /**
     * Review fix: the two-person control's decision rights, bound to their seat role (deputy_ceo: warnings, renewals,
     * performance monitoring; ceo: thank-you approval). Never moved through the API.
     */
    public const array SEAT_BOUND = ['warnings.decide', 'contracts.renewals.decide', 'performance.monitor', 'thank_you.approve'];

    public function isSensitive(): bool
    {
        foreach (self::SENSITIVE as $rule) {
            $match = str_ends_with($rule, '.*')
                ? str_starts_with($this->value, substr($rule, 0, -1))
                : $this->value === $rule;

            if ($match) {
                return true;
            }
        }

        return false;
    }
}
