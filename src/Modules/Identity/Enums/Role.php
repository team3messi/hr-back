<?php

declare(strict_types=1);

namespace Modules\Identity\Enums;

/**
 * The 7 system roles. Roles stack; every user with an employee record also has `employee`.
 * "Department manager" is not a role: it is derived from departments.manager_employee_id.
 */
enum Role: string
{
    case Employee = 'employee';
    case Hr = 'hr';
    case Administration = 'administration';
    case Ceo = 'ceo';
    /** معاون المدير التنفيذي (owner decision 2026-11-19): an executive approver, separate from the read-only auditor. */
    case DeputyCeo = 'deputy_ceo';
    case Auditor = 'auditor';
    case SystemAdmin = 'system_admin';
    case Owner = 'owner';
    /** Phase 4 (K11): runs the store; granted/revoked by Administration (roles.grant_storekeeper) or system_admin. */
    case Storekeeper = 'storekeeper';

    /**
     * Default permissions (approved matrix, docs/PHASE_1_PLAN.md section 4).
     * Applied only when a role is first created; afterwards system_admin manages them.
     *
     * @return list<Permission>
     */
    public function defaultPermissions(): array
    {
        return match ($this) {
            self::Hr => [
                Permission::EmployeesViewAll,
                Permission::EmployeesManage,
                Permission::EmployeesViewFinancial,
                Permission::AccountsManage,
                Permission::OrganizationManage,
                Permission::ContractsViewAll,
                Permission::ContractsManage,
                Permission::DocumentsViewAll,
                Permission::DocumentsManage,
                Permission::DocumentTypesManage,
                Permission::SchedulesViewAll,
                Permission::SchedulesManage,
                Permission::LeaveTypesManage,
                Permission::LeaveViewAll,
                Permission::LeaveBalancesManage,
                Permission::LeaveRecordAnyDate,
                Permission::DelegationsManage,
                Permission::RequestsViewAll,
                Permission::AttendanceViewAll,
                Permission::AttendanceManage,
                Permission::AttendanceDevices,
                Permission::StoreViewAll,
                Permission::CustodyViewAll,
                Permission::EvaluationsViewAll,
                Permission::EvaluationsRespond,
                Permission::PerformanceMonitor,
                Permission::DepartmentReportsViewAll,
                Permission::LetterTemplatesManage,
                Permission::WarningsManage,
                Permission::ContractRenewalsManage,
                Permission::CircularsViewAll,
                Permission::MemosViewAll,
            ],
            self::Administration => [
                Permission::EmployeesViewAll,
                Permission::EmployeesViewFinancial,
                Permission::OrganizationManage,
                Permission::ContractsViewAll,
                Permission::DocumentsViewAll,
                Permission::SchedulesViewAll,
                Permission::SettingsManage,
                Permission::AuditView,
                Permission::LeaveViewAll,
                Permission::ApprovalChainsManage,
                Permission::RequestsViewAll,
                Permission::FaultReportsManage,
                Permission::AttendanceViewAll,
                Permission::StoreManageCatalog,
                Permission::StoreAdjustStock,
                Permission::StoreViewAll,
                Permission::CustodyViewAll,
                Permission::CustodyWriteOff,
                Permission::InventoryManage,
                Permission::RolesGrantStorekeeper,
                Permission::EvaluationsViewAll,
                Permission::PerformanceManage,
                Permission::PerformanceMonitor,
                Permission::DepartmentReportsViewAll,
                Permission::ThankYouDraft,
                Permission::WarningsDecide,
                Permission::ContractRenewalsDecide,
                Permission::CircularsPublishOrg,
                Permission::CircularsViewAll,
                Permission::MemosViewAll,
                Permission::IssuesManage,
            ],
            self::Ceo => [
                Permission::EmployeesViewAll,
                Permission::AttendanceViewAll,
                Permission::ThankYouDraft,
                Permission::ThankYouApprove,
            ],
            self::DeputyCeo => [
                Permission::EmployeesViewAll,
                Permission::AttendanceViewAll,
            ],
            self::SystemAdmin => [
                Permission::AttendanceDevices,
                Permission::RolesManage,
                Permission::SettingsManage,
                Permission::AuditView,
            ],
            self::Storekeeper => [
                Permission::StoreManageCatalog,
                Permission::StoreReceiveStock,
                Permission::StoreHandover,
                Permission::StoreViewAll,
                Permission::CustodyViewAll,
                Permission::CustodyManage,
            ],
            self::Auditor => [
                Permission::PerformanceMonitor,
            ],
            self::Employee, self::Owner => [],
        };
    }
}
