<?php

declare(strict_types=1);

namespace Modules\Exports\Enums;

use LogicException;

/**
 * The exportable lists (§6b). Each maps to ONE existing list route (M-15); the export runs that route as the requester,
 * so scope, filters and masking are the list's own. There is deliberately no complaint list (only the Deputy CEO's
 * counts) and no audit-log export (Q6).
 */
enum ExportList: string
{
    case Employees = 'employees';
    case AttendanceDaily = 'attendance_daily';
    case AttendanceMonthly = 'attendance_monthly';
    case LeaveRequests = 'leave_requests';
    case LeaveBalances = 'leave_balances';
    case Contracts = 'contracts';
    case Requests = 'requests';
    case ItemRequests = 'item_requests';
    case CustodyEmployee = 'custody_employee';
    case CustodyDepartment = 'custody_department';
    case EvaluationSummaries = 'evaluation_summaries';
    case DepartmentReports = 'department_reports';
    case CircularAcknowledgments = 'circular_acknowledgments';
    case ReportAttendanceMonthly = 'report_attendance_monthly';
    case ReportLateness = 'report_lateness';
    case ReportLeaveBalances = 'report_leave_balances';
    case ReportContractsEnding = 'report_contracts_ending';
    case ReportCustody = 'report_custody';
    case ReportHeadcount = 'report_headcount';
    case ReportRequests = 'report_requests';
    case ReportEvaluationCompletion = 'report_evaluation_completion';
    case ReportComplaintCounts = 'report_complaint_counts';

    /** PHASE_11 X1: the correspondence register (its list route, as the requester: C4 exclusion included); HR, CEO, Deputy. */
    case Correspondence = 'correspondence';

    /** D8 (STORE_IMPORT_PLAN): the store workbook (two sheets, the import layout); `store.import` holders only, xlsx. */
    case StoreWorkbook = 'store_workbook';

    /** ROOMS_PLAN R10 / §5: the rooms' contents, one sheet per room in the paper form's layout; R11 viewers, xlsx. */
    case RoomInventory = 'room_inventory';

    /**
     * Built from the module itself, not from a list route: the store workbook (StoreWorkbookSource) and the room
     * inventory forms (RoomInventorySource). Spreadsheets meant for re-import: xlsx only.
     */
    public function isWorkbook(): bool
    {
        return $this === self::StoreWorkbook || $this === self::RoomInventory;
    }

    /**
     * The formats this export is offered in (the workbook is a re-importable spreadsheet: xlsx only).
     *
     * @return list<ExportFormat>
     */
    public function formats(): array
    {
        return $this->isWorkbook() ? [ExportFormat::Xlsx] : ExportFormat::cases();
    }

    /** Ready-made reports are not employee lists (the no-employee-record rule does not apply to them). */
    public function isReport(): bool
    {
        return str_starts_with($this->value, 'report_');
    }

    /**
     * The filters a report takes (§6d); null for a list (its own route's request rules decide).
     *
     * @return list<string>|null
     */
    public function reportFilters(): ?array
    {
        return match ($this) {
            self::ReportAttendanceMonthly, self::ReportLateness => ['department_id', 'year', 'month', 'employment_type'],
            self::ReportLeaveBalances => ['department_id', 'at', 'employment_type'],
            self::ReportContractsEnding => ['days', 'employment_type'],
            self::ReportCustody => ['department_id', 'employee_id'],
            self::ReportHeadcount => ['department_id', 'employment_type'],
            self::ReportRequests => ['from', 'to', 'type'],
            self::ReportEvaluationCompletion, self::ReportComplaintCounts => ['year', 'month'],
            default => null,
        };
    }

    /**
     * Filters that name the record the list belongs to (part of the route path): always a UUID.
     *
     * @return list<string>
     */
    public function requiredFilters(): array
    {
        return match ($this) {
            self::CustodyEmployee, self::EvaluationSummaries => ['employee_id'],
            self::CustodyDepartment => ['department_id'],
            self::CircularAcknowledgments => ['circular_id'],
            default => [],
        };
    }

    /**
     * Filters that, when present, select another route of the same list (one employee's records); also UUIDs.
     *
     * @return list<string>
     */
    public function pathFilters(): array
    {
        return match ($this) {
            self::AttendanceDaily, self::AttendanceMonthly, self::LeaveBalances, self::Contracts => ['employee_id'],
            default => $this->requiredFilters(),
        };
    }

    /**
     * Filters to probe the list with in the catalog; null = the list needs a record filter, not probed.
     *
     * @return array<string, int|string>|null
     */
    public function catalogProbe(): ?array
    {
        return match ($this) {
            self::Employees, self::LeaveRequests, self::LeaveBalances, self::Contracts, self::ItemRequests,
            self::DepartmentReports, self::Correspondence => [],
            self::Requests => ['scope' => 'mine'],
            self::ReportAttendanceMonthly, self::ReportLateness, self::ReportEvaluationCompletion, self::ReportComplaintCounts => [
                'year' => (int) now()->format('Y'), 'month' => (int) now()->format('n'),
            ],
            self::ReportLeaveBalances, self::ReportContractsEnding, self::ReportCustody, self::ReportHeadcount, self::ReportRequests => [],
            self::StoreWorkbook, self::RoomInventory => [],
            default => null,
        };
    }

    /**
     * The list route (under /api/v1) and its query for these (validated) filters. Reports have their own sources
     * (ReportSource); this is only called for lists.
     *
     * @param  array<string, mixed>  $filters
     * @return array{0: string, 1: array<string, mixed>}
     */
    public function route(array $filters): array
    {
        $employee = isset($filters['employee_id']) && is_string($filters['employee_id']) ? $filters['employee_id'] : null;
        $without = fn (string ...$keys): array => array_diff_key($filters, array_flip($keys));

        return match ($this) {
            self::Employees => ['employees', $filters],
            self::AttendanceDaily => $employee !== null
                ? ["employees/{$employee}/attendance", $without('employee_id')]
                : ['attendance/department', $filters],
            self::AttendanceMonthly => $employee !== null
                ? ["employees/{$employee}/attendance/monthly", $without('employee_id')]
                : ['attendance/monthly', $filters],
            self::LeaveRequests => ['leave-requests', $filters],
            self::LeaveBalances => $employee !== null
                ? ["employees/{$employee}/leave-balances", $without('employee_id')]
                : ['leave-balances', $filters],
            self::Contracts => $employee !== null
                ? ["employees/{$employee}/contracts", $without('employee_id')]
                : ['contracts', $filters],
            self::Requests => ['requests/feed', $filters],
            self::ItemRequests => ['item-requests', $filters],
            self::CustodyEmployee => ["employees/{$this->segment($filters, 'employee_id')}/custody", $without('employee_id')],
            self::CustodyDepartment => ["departments/{$this->segment($filters, 'department_id')}/custody", $without('department_id')],
            self::EvaluationSummaries => ["employees/{$this->segment($filters, 'employee_id')}/evaluations/summary", $without('employee_id')],
            self::DepartmentReports => ['department-reports', $filters],
            self::Correspondence => ['correspondence', $filters],
            self::CircularAcknowledgments => ["circulars/{$this->segment($filters, 'circular_id')}/recipients", $without('circular_id')],
            default => throw new LogicException("{$this->value} is a report or the store workbook: see ReportSource / StoreWorkbookSource."),
        };
    }

    /** @param  array<string, mixed>  $filters */
    private function segment(array $filters, string $key): string
    {
        $value = $filters[$key] ?? null;

        return is_string($value) ? rawurlencode($value) : '';
    }
}
