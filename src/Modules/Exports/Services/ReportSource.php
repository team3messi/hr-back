<?php

declare(strict_types=1);

namespace Modules\Exports\Services;

use Modules\Exports\Enums\ExportList;
use Modules\Identity\Models\User;

/**
 * The ready-made reports: each one is an existing list run AS THE REQUESTER (ListSource, so the same
 * scope, masking and filters as the screen), then projected or grouped into counts. Nothing reads models directly, so
 * a report never holds a row, a name or a count the requester could not list.
 */
final readonly class ReportSource
{
    public function __construct(private ListSource $lists) {}

    /**
     * Whether the requester may run the report with these filters now: the status of its source (200, 422 or other).
     *
     * @param  array<string, mixed>  $filters
     */
    public function probe(User $user, ExportList $report, array $filters): int
    {
        return match ($report) {
            ExportList::ReportAttendanceMonthly, ExportList::ReportLateness => $this->attendanceProbe($user, $filters),
            ExportList::ReportPeriod => $this->periodProbe($user, $filters),
            default => $this->lists->status($user, ...$this->source($report, $filters)),
        };
    }

    /**
     * The report's rows (already projected; the writer flattens them like list rows).
     *
     * @param  array<string, mixed>  $filters
     * @return array{status: int, rows: list<array<mixed>>, overflow: bool}
     */
    public function build(User $user, ExportList $report, array $filters, string $locale, int $max): array
    {
        if ($report === ExportList::ReportAttendanceMonthly || $report === ExportList::ReportLateness) {
            return $this->attendance($user, $report, $filters, $locale, $max);
        }

        if ($report === ExportList::ReportPeriod) {
            return $this->period($user, $filters, $locale, $max);
        }

        [$path, $query] = $this->source($report, $filters);
        $source = $this->lists->all($user, $path, $query, $locale, $max);

        if ($source['status'] !== 200 || $source['overflow']) {
            return $source;
        }

        $rows = match ($report) {
            ExportList::ReportLeaveBalances => $this->leaveBalances($source['rows']),
            ExportList::ReportContractsEnding => $this->contractsEnding($user, $locale, $source['rows']),
            ExportList::ReportCustody => $this->custody($source['rows']),
            ExportList::ReportHeadcount => $this->counts($source['rows'], fn (array $r): array => [
                'department' => self::text($r, 'department', 'name'), 'employment_type' => self::text($r, 'employment_type'),
            ]),
            ExportList::ReportRequests => $this->counts($source['rows'], fn (array $r): array => [
                'type' => self::text($r, 'type'), 'status' => self::text($r, 'status'),
            ]),
            ExportList::ReportEvaluationCompletion => $this->evaluators($source['rows']),
            default => $source['rows'],
        };

        return ['status' => 200, 'rows' => $rows, 'overflow' => false];
    }

    /**
     * The identities of the source rows the report is built from, as the requester may read them now; null when the
     * source is closed. Counts-only sources without row ids (the complaint counts) give [].
     *
     * @param  array<string, mixed>  $filters
     * @return list<string>|null
     */
    public function keys(User $user, ExportList $report, array $filters, string $locale): ?array
    {
        if ($report === ExportList::ReportComplaintCounts) {
            return $this->probe($user, $report, $filters) === 200 ? [] : null;
        }

        if ($report === ExportList::ReportPeriod) {
            $source = $this->lists->one($user, 'period-reports', self::periodQuery($filters), $locale);

            if ($source['status'] !== 200) {
                return null;
            }

            $data = is_array($source['body']['data'] ?? null) ? $source['body']['data'] : [];
            $rows = array_values(array_filter(is_array($data['employees'] ?? null) ? $data['employees'] : [], 'is_array'));

            return array_values(array_unique(array_filter(array_map(ListSource::rowKey(...), $rows))));
        }

        $rows = [];

        if ($report === ExportList::ReportAttendanceMonthly || $report === ExportList::ReportLateness) {
            $departments = $this->attendanceDepartments($user, $filters);

            if ($departments === null) {
                return null;
            }

            foreach ($departments as $department) {
                $source = $this->lists->one($user, 'attendance/monthly', [
                    ...array_intersect_key($filters, array_flip(['year', 'month'])), 'department_id' => $department,
                ], $locale);

                if ($source['status'] !== 200) {
                    return null;
                }

                $data = is_array($source['body']['data'] ?? null) ? $source['body']['data'] : [];
                array_push($rows, ...array_values(array_filter(is_array($data['employees'] ?? null) ? $data['employees'] : [], 'is_array')));
            }
        } else {
            [$path, $query] = $this->source($report, $filters);
            $source = $this->lists->all($user, $path, $query, $locale, PHP_INT_MAX);

            if ($source['status'] !== 200) {
                return null;
            }

            $rows = $source['rows'];
        }

        return array_values(array_unique(array_filter(array_map(ListSource::rowKey(...), $rows))));
    }

    /**
     * The source route and query of a single-source report.
     *
     * @param  array<string, mixed>  $filters
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function source(ExportList $report, array $filters): array
    {
        $only = fn (string ...$keys): array => array_intersect_key($filters, array_flip($keys));

        return match ($report) {
            ExportList::ReportLeaveBalances => ['leave-balances', [
                ...$only('department_id', 'employment_type'), ...(isset($filters['at']) ? ['date' => $filters['at']] : []),
            ]],
            ExportList::ReportContractsEnding => ['contracts', [
                ...$only('employment_type'), 'ends_before' => now()->addDays(self::days($filters))->toDateString(),
            ]],
            ExportList::ReportCustody => ['custody', [...$only('department_id', 'employee_id'), 'status' => 'open']],
            ExportList::ReportHeadcount => ['employees', [...$only('department_id', 'employment_type'), 'status' => 'active']],
            ExportList::ReportRequests => ['requests/feed', [...$only('from', 'to', 'type'), 'scope' => 'team']],
            ExportList::ReportEvaluationCompletion => ['performance/consistency', $only('year', 'month')],
            default => ['complaints/stats/monthly', $only('year', 'month')],
        };
    }

    /**
     * report_contracts_ending: `days` (default 30, 1–365; validated by RequestExport).
     *
     * @param  array<string, mixed>  $filters
     */
    public static function days(array $filters): int
    {
        $days = $filters['days'] ?? 30;

        return is_int($days) ? $days : (is_string($days) && ctype_digit($days) ? (int) $days : 30);
    }

    /**
     * report_period: open when the route answers 200 for these filters; in the catalog (no employee or team yet) a
     * 422 also means the requester may read it (a 403 means they are not a reader).
     *
     * @param  array<string, mixed>  $filters
     */
    private function periodProbe(User $user, array $filters): int
    {
        $status = $this->lists->status($user, 'period-reports', self::periodQuery($filters));
        $subject = isset($filters['employee_id']) || isset($filters['department_id']);

        return ! $subject && $status === 422 ? 200 : $status;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private static function periodQuery(array $filters): array
    {
        return array_intersect_key($filters, array_flip(['employee_id', 'department_id', 'from', 'to']));
    }

    /**
     * report_period: the route's rows (one per employee) and its totals row, exactly as the requester reads them.
     *
     * @param  array<string, mixed>  $filters
     * @return array{status: int, rows: list<array<mixed>>, overflow: bool}
     */
    private function period(User $user, array $filters, string $locale, int $max): array
    {
        $source = $this->lists->one($user, 'period-reports', self::periodQuery($filters), $locale);

        if ($source['status'] !== 200) {
            return ['status' => $source['status'], 'rows' => [], 'overflow' => false];
        }

        $data = is_array($source['body']['data'] ?? null) ? $source['body']['data'] : [];
        $rows = array_values(array_filter(is_array($data['employees'] ?? null) ? $data['employees'] : [], 'is_array'));

        if (count($rows) > $max) {
            return ['status' => 200, 'rows' => [], 'overflow' => true];
        }

        $rows = array_map(fn (array $r): array => array_diff_key($r, ['employee_id' => true]), $rows);

        if (is_array($data['totals'] ?? null) && count($rows) > 1) {
            $rows[] = ['employee_number' => null, 'name' => __('exports.total', [], $locale), 'department' => null, ...$data['totals']];
        }

        return ['status' => 200, 'rows' => $rows, 'overflow' => false];
    }

    /** @param  array<string, mixed>  $filters */
    private function attendanceProbe(User $user, array $filters): int
    {
        $departments = $this->attendanceDepartments($user, $filters);

        if ($departments === null) {
            return 403;
        }

        return $departments === [] ? 200 : $this->lists->status($user, 'attendance/monthly', [
            ...array_intersect_key($filters, array_flip(['year', 'month', 'employment_type'])), 'department_id' => $departments[0],
        ]);
    }

    /**
     * The departments to read: the one asked for, or every top-level department the requester's department list shows
     * (attendance/monthly covers a whole subtree). Null when the requester may not list departments.
     *
     * @param  array<string, mixed>  $filters
     * @return list<string>|null
     */
    private function attendanceDepartments(User $user, array $filters): ?array
    {
        if (isset($filters['department_id']) && is_string($filters['department_id'])) {
            return [$filters['department_id']];
        }

        $list = $this->lists->all($user, 'departments', [], 'en', 10000);

        if ($list['status'] !== 200) {
            return null;
        }

        $ids = array_column($list['rows'], 'id');
        $roots = [];

        foreach ($list['rows'] as $department) {
            $parent = $department['parent_id'] ?? null;

            if (isset($department['id']) && is_string($department['id']) && ! in_array($parent, $ids, true)) {
                $roots[] = $department['id'];
            }
        }

        return $roots;
    }

    /**
     * report_attendance_monthly: per employee + the department total row. report_lateness: only employees with
     * lateness, highest first, with their number and name from the requester's own employees list.
     *
     * @param  array<string, mixed>  $filters
     * @return array{status: int, rows: list<array<mixed>>, overflow: bool}
     */
    private function attendance(User $user, ExportList $report, array $filters, string $locale, int $max): array
    {
        $departments = $this->attendanceDepartments($user, $filters);

        if ($departments === null) {
            return ['status' => 403, 'rows' => [], 'overflow' => false];
        }

        $period = array_intersect_key($filters, array_flip(['year', 'month', 'employment_type']));
        $employees = [];
        $totals = [];

        foreach ($departments as $department) {
            $source = $this->lists->one($user, 'attendance/monthly', [...$period, 'department_id' => $department], $locale);

            if ($source['status'] !== 200) {
                return ['status' => $source['status'], 'rows' => [], 'overflow' => false];
            }

            $data = is_array($source['body']['data'] ?? null) ? $source['body']['data'] : [];
            array_push($employees, ...array_values(array_filter(is_array($data['employees'] ?? null) ? $data['employees'] : [], 'is_array')));

            if (is_array($data['total'] ?? null)) {
                $totals[] = ['department_id' => $department, ...$data['total']];
            }

            if (count($employees) > $max) {
                return ['status' => 200, 'rows' => [], 'overflow' => true];
            }
        }

        $names = $this->employeeNames($user, $locale);
        $person = function (array $r) use ($names): array {
            $id = is_string($r['employee_id'] ?? null) ? $r['employee_id'] : '';

            return ['employee_id' => $id, ...($names[$id] ?? ['employee_number' => null, 'full_name_ar' => null, 'full_name_en' => null])];
        };

        if ($report === ExportList::ReportAttendanceMonthly) {
            $rows = array_map(fn (array $r): array => [...$person($r), ...array_diff_key($r, ['employee_id' => true])], $employees);

            return ['status' => 200, 'rows' => [...$rows, ...$totals], 'overflow' => false];
        }

        $late = array_values(array_filter($employees, fn (array $r): bool => self::number($r, 'lateness_minutes') > 0
            || self::number($r, 'late_minutes') > 0 || self::number($r, 'early_leave_minutes') > 0));
        usort($late, fn (array $a, array $b): int => self::number($b, 'lateness_minutes') <=> self::number($a, 'lateness_minutes'));
        $rows = array_map(fn (array $r): array => [
            ...$person($r),
            'late_days' => $r['late_days'] ?? null,
            'late_minutes' => $r['late_minutes'] ?? null,
            'early_leave_days' => $r['early_leave_days'] ?? null,
            'early_leave_minutes' => $r['early_leave_minutes'] ?? null,
            'lateness_minutes' => $r['lateness_minutes'] ?? null,
        ], $late);

        return ['status' => 200, 'rows' => $rows, 'overflow' => false];
    }

    /** @return array<string, array{employee_number: mixed, full_name_ar: mixed, full_name_en: mixed}> employee id → number and names, as the requester's own employees list shows them (owner-approved columns) */
    private function employeeNames(User $user, string $locale): array
    {
        $list = $this->lists->all($user, 'employees', [], $locale, 100000);
        $names = [];

        foreach ($list['rows'] as $employee) {
            if (is_string($employee['id'] ?? null)) {
                $names[$employee['id']] = [
                    'employee_number' => $employee['employee_number'] ?? null,
                    'full_name_ar' => $employee['full_name_ar'] ?? null,
                    'full_name_en' => $employee['full_name_en'] ?? null,
                ];
            }
        }

        return $names;
    }

    /**
     * @param  list<array<mixed>>  $rows
     * @return list<array<mixed>>
     */
    private function leaveBalances(array $rows): array
    {
        $out = [];

        foreach ($rows as $row) {
            $employee = is_array($row['employee'] ?? null) ? $row['employee'] : [];

            foreach (is_array($row['balances'] ?? null) ? $row['balances'] : [] as $balance) {
                if (! is_array($balance)) {
                    continue;
                }

                $out[] = [
                    'employee_number' => $employee['employee_number'] ?? null,
                    'name' => $employee['name'] ?? null,
                    'department' => self::text($employee, 'department', 'name'),
                    'leave_type' => self::text($balance, 'leave_type', 'name'),
                    'entitlement' => $balance['entitlement'] ?? null,
                    'used' => $balance['used'] ?? null,
                    'available' => $balance['available'] ?? null,
                ];
            }
        }

        return $out;
    }

    /**
     * report_contracts_ending: exactly the approved columns: employee, department, employment type,
     * contract end and renewal case status. The employee's details come from the requester's own employees list and
     * the status from their own renewals list; no other contract field (and so never a salary) is written.
     *
     * @param  list<array<mixed>>  $contracts
     * @return list<array<mixed>>
     */
    private function contractsEnding(User $user, string $locale, array $contracts): array
    {
        $employees = [];

        foreach ($this->lists->all($user, 'employees', [], $locale, 100000)['rows'] as $employee) {
            if (is_string($employee['id'] ?? null)) {
                $employees[$employee['id']] = $employee;
            }
        }

        $renewals = [];

        foreach ($this->lists->all($user, 'contract-renewals', [], $locale, 100000)['rows'] as $case) {
            if (is_string($case['contract_id'] ?? null)) {
                $renewals[$case['contract_id']] = $case['status'] ?? null;
            }
        }

        return array_map(function (array $contract) use ($employees, $renewals): array {
            $employeeId = is_string($contract['employee_id'] ?? null) ? $contract['employee_id'] : '';
            $employee = $employees[$employeeId] ?? [];
            $contractId = is_string($contract['id'] ?? null) ? $contract['id'] : '';

            return [
                'employee_id' => $employeeId,
                'employee_number' => $employee['employee_number'] ?? null,
                'full_name_ar' => $employee['full_name_ar'] ?? null,
                'full_name_en' => $employee['full_name_en'] ?? null,
                'department' => self::text($employee, 'department', 'name'),
                'employment_type' => $employee['employment_type'] ?? null,
                'ends_on' => $contract['ends_on'] ?? null,
                'renewal_status' => $renewals[$contractId] ?? null,
            ];
        }, $contracts);
    }

    /**
     * @param  list<array<mixed>>  $rows
     * @return list<array<mixed>>
     */
    private function custody(array $rows): array
    {
        return array_map(fn (array $r): array => [
            'holder' => self::text($r, 'holder_employee', 'name') ?? self::text($r, 'holder_department', 'name'),
            'holder_type' => $r['holder_type'] ?? null,
            'item' => self::text($r, 'item', 'name'),
            'quantity' => $r['open_quantity'] ?? ($r['quantity'] ?? null),
            'since' => $r['opened_at'] ?? null,
        ], $rows);
    }

    /**
     * Counts by the given grouping, then one totals row.
     *
     * @param  list<array<mixed>>  $rows
     * @param  callable(array<mixed>): array<string, string|null>  $group
     * @return list<array<mixed>>
     */
    private function counts(array $rows, callable $group): array
    {
        $keys = [];
        $tally = [];

        foreach ($rows as $row) {
            $key = $group($row);
            $id = json_encode($key, JSON_THROW_ON_ERROR);
            $keys[$id] = $key;
            $tally[$id] = ($tally[$id] ?? 0) + 1;
        }

        $out = [];

        foreach ($keys as $id => $key) {
            $out[] = [...$key, 'count' => $tally[$id]];
        }

        if ($out !== []) {
            $out[] = [...array_map(fn (): ?string => null, $group([])), 'count' => count($rows), 'total' => __('exports.total')];
        }

        return $out;
    }

    /**
     * @param  list<array<mixed>>  $rows
     * @return list<array<mixed>>
     */
    private function evaluators(array $rows): array
    {
        $out = [];

        foreach ($rows as $row) {
            foreach (is_array($row['evaluators'] ?? null) ? $row['evaluators'] : [] as $evaluator) {
                if (! is_array($evaluator)) {
                    continue;
                }

                $out[] = [
                    'evaluator' => self::text($evaluator, 'evaluator', 'name'),
                    'forms' => $evaluator['forms'] ?? null,
                    'done' => $evaluator['done'] ?? null,
                    'completion_rate' => $evaluator['completion_rate'] ?? null,
                    'uniform_ratings' => $evaluator['uniform_grades'] ?? null,
                ];
            }
        }

        return $out;
    }

    /** @param  array<mixed>  $row */
    private static function text(array $row, string ...$path): ?string
    {
        $value = $row;

        foreach ($path as $key) {
            $value = is_array($value) ? ($value[$key] ?? null) : null;
        }

        return is_string($value) ? $value : null;
    }

    /** @param  array<mixed>  $row */
    private static function number(array $row, string $key): float
    {
        $value = $row[$key] ?? 0;

        return is_int($value) || is_float($value) ? (float) $value : 0.0;
    }
}
