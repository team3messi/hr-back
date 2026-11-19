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

    // Phase 2 (E12)
    case LeaveTypesManage = 'leave_types.manage';
    case LeaveViewAll = 'leave.view_all';
    case LeaveBalancesManage = 'leave_balances.manage';
    case LeaveRecordAnyDate = 'leave.record_any_date';
    case ApprovalChainsManage = 'approval_chains.manage';
    case DelegationsManage = 'delegations.manage';
    case RequestsViewAll = 'requests.view_all';
    case FaultReportsManage = 'fault_reports.manage';

    // Phase 3 (T6)
    case AttendanceViewAll = 'attendance.view_all';
    case AttendanceManage = 'attendance.manage';
    case AttendanceDevices = 'attendance.devices';

    // Phase 4 (K11)
    case StoreManageCatalog = 'store.manage_catalog';
    case StoreReceiveStock = 'store.receive_stock';
    case StoreHandover = 'store.handover';
    case StoreAdjustStock = 'store.adjust_stock';
    case StoreViewAll = 'store.view_all';
    case CustodyViewAll = 'custody.view_all';
    case CustodyManage = 'custody.manage';
    case CustodyWriteOff = 'custody.write_off';
    case InventoryManage = 'inventory.manage';
    case RolesGrantStorekeeper = 'roles.grant_storekeeper';

    // Phase 6 (M3, M5, M7)
    case EvaluationsViewAll = 'evaluations.view_all';
    case EvaluationsRespond = 'evaluations.respond';
    case PerformanceManage = 'performance.manage';
    case PerformanceMonitor = 'performance.monitor';
    case DepartmentReportsViewAll = 'department_reports.view_all';

    // Phase 7 (G1–G6)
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
}
