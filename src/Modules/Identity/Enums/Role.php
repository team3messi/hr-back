<?php

declare(strict_types=1);

namespace Modules\Identity\Enums;

/**
 * The 6 system roles (V1: CEO → Deputy CEO → HR → department head → employee, + system admin, storekeeper). Roles stack; every user with an employee record also has `employee`.
 * "Department manager" is not a role: it is derived from departments.manager_employee_id.
 */
enum Role: string
{
    case Employee = 'employee';
    /** HR = "الإدارة والموارد البشرية": Administration and HR are ONE role (decision V1). */
    case Hr = 'hr';
    case Ceo = 'ceo';
    /**
     * معاون المدير التنفيذي: final decision on warnings and contract renewals (V3), complaints against the CEO (V2),
     * the complaint counts and reports (V4), the complaint access-log oversight (V15).
     */
    case DeputyCeo = 'deputy_ceo';
    case SystemAdmin = 'system_admin';
    /** K11: runs the store; optional, granted/revoked by HR (V5). */
    case Storekeeper = 'storekeeper';

    /**
     * Default permissions (the permission matrix, updated by V1). Applied when a role is first created and for
     * permissions added later; changes made in the panel are never overwritten.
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
                Permission::SettingsManage,
                Permission::AuditView,
                Permission::LeaveTypesManage,
                Permission::LeaveViewAll,
                Permission::LeaveBalancesManage,
                Permission::LeaveRecordAnyDate,
                Permission::ApprovalChainsManage,
                Permission::DelegationsManage,
                Permission::RequestsViewAll,
                Permission::FaultReportsManage,
                Permission::AttendanceViewAll,
                Permission::AttendanceManage,
                Permission::AttendanceDevices,
                Permission::StoreManageCatalog,
                Permission::StoreAdjustStock,
                Permission::StoreViewAll,
                Permission::CustodyViewAll,
                Permission::CustodyWriteOff,
                Permission::InventoryManage,
                Permission::InventoryConduct,
                Permission::RolesGrantStorekeeper,
                Permission::EvaluationsViewAll,
                Permission::EvaluationsRespond,
                Permission::PerformanceManage,
                // Security audit H-10: performance.monitor is the Deputy CEO's (V4), not HR's.
                Permission::DepartmentReportsViewAll,
                Permission::LetterTemplatesManage,
                Permission::ThankYouDraft,
                Permission::WarningsManage,
                Permission::ContractRenewalsManage,
                Permission::CircularsPublishOrg,
                Permission::CircularsViewAll,
                Permission::MemosViewAll,
                Permission::IssuesManage,
                Permission::ClearanceManage,
                Permission::StoreImport,
                Permission::HrImportsManage,
                Permission::CustodyImportDisputesDecide,
                Permission::CorrespondenceManage,
                Permission::RecruitmentManage,
                Permission::TrainingManage,
            ],
            self::Ceo => [
                // V48: the CEO creates accounts and gives roles and permissions to every employee.
                Permission::AccountsManage,
                Permission::RolesManage,
                Permission::EmployeesViewAll,
                Permission::AttendanceViewAll,
                Permission::ThankYouDraft,
                Permission::ThankYouApprove,
            ],
            self::DeputyCeo => [
                Permission::EmployeesViewAll,
                Permission::AttendanceViewAll,
                Permission::WarningsDecide,
                Permission::ContractRenewalsDecide,
                Permission::PerformanceMonitor,
            ],
            self::SystemAdmin => [
                // Security audit G-05: device registration (attendance.devices) stays with HR only.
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
                Permission::StoreImport,
                Permission::InventoryConduct,
            ],
            self::Employee => [],
        };
    }
}
