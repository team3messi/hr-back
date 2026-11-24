<?php

declare(strict_types=1);

namespace Modules\HrImports\Kinds;

use Carbon\CarbonImmutable;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\HrImports\Contracts\HrImportKindHandler;
use Modules\HrImports\Enums\HrImportChoice;
use Modules\HrImports\Enums\HrImportKind;
use Modules\HrImports\Models\HrImport;
use Modules\HrImports\Models\HrImportRow;
use Modules\HrImports\Services\RowCheck;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Leave\Actions\RecordOpeningBalance;
use Modules\Leave\Enums\BalanceMode;
use Modules\Leave\Enums\LedgerKind;
use Modules\Leave\Models\LeaveBalanceEntry;
use Modules\Leave\Models\LeaveType;
use Modules\Shared\Services\OwnRecordGuard;
use Modules\Store\Services\Decimal;
use Modules\Store\Services\Import\ImportText;

/**
 * Opening leave balances (go-live, D9) as of the upload's `as_of`: one row = one employee and leave type, applied
 * through RecordOpeningBalance with the single endpoint's rules:
 *  - `leave_balances.manage`, never on one's own record (H-04, LeaveBalancePolicy);
 *  - an ACTIVE employee (by employee number), a leave type with a balance (accrual_monthly or annual_grant, by its
 *    Arabic name), as_of not before the hire date; the ledger year is as_of's year;
 *  - entitled (required) and carried over (optional, empty = 0): numbers ≥ 0 with at most 2 decimals, total ≤ 9999;
 *  - ONE opening entry = entitled + carried over: an opening resets its year, and a separate carry_over credit dated
 *    as_of would be folded into it and ignored by the balance (BalanceCalculator), so the total is the opening;
 *  - the same employee and type twice in the file → an error on both; an existing opening for that type and year →
 *    needs_choice (skip only: never a silent second opening; later corrections are adjustments).
 * as_of may be after today (the go-live date); the single endpoint refuses a future date, the import does not.
 */
final readonly class OpeningBalancesKind implements HrImportKindHandler
{
    private const array TEXT_FIELDS = ['employee_number', 'leave_type'];

    private const string MAX_TOTAL = '9999.00';

    public function __construct(private RecordOpeningBalance $openings) {}

    public function check(HrImport $import, array $rows, User $uploader): void
    {
        $lookup = $this->lookup();
        $asOf = $import->as_of === null ? null : CarbonImmutable::parse($import->as_of->toDateString());
        $pairs = [];

        foreach ($this->active($rows) as $row) {
            $key = $this->pairKey($row, $lookup);

            if ($key !== null) {
                $pairs[$key] = ($pairs[$key] ?? 0) + 1;
            }
        }

        foreach ($rows as $row) {
            $this->checkRow(new RowCheck($row), $row, $uploader, $lookup, $asOf, $pairs);
        }
    }

    public function apply(HrImport $import, array $rows, User $uploader): array
    {
        $lookup = $this->lookup();
        $asOf = CarbonImmutable::parse(($import->as_of ?? now())->toDateString());

        foreach ($rows as $row) {
            $employee = $lookup['employees'][ImportText::key($row->data['employee_number'] ?? null)];
            $type = $lookup['types'][ImportText::key($row->data['leave_type'] ?? null)][0];
            $total = $this->total($row->data);

            $this->openings->handle($employee, $type, (float) $total, $asOf, $uploader->id);
        }

        return [];
    }

    /**
     * @param  array{employees: array<string, Employee>, types: array<string, list<LeaveType>>}  $lookup
     * @param  array<string, int>  $pairs
     */
    private function checkRow(RowCheck $check, HrImportRow $row, User $uploader, array $lookup, ?CarbonImmutable $asOf, array $pairs): void
    {
        $data = $row->data;

        foreach ((array) ($data['_formula'] ?? []) as $field) {
            $check->error('formula_without_value', ['column' => $this->header((string) $field)]);
        }

        foreach (self::TEXT_FIELDS as $field) {
            if (ImportText::isUnsafe(ImportText::clean($data[$field] ?? null))) {
                $check->error('formula_text', ['column' => $this->header($field)]);
            }
        }

        $number = ImportText::clean($data['employee_number'] ?? null);
        $employee = $number === '' ? null : ($lookup['employees'][ImportText::key($number)] ?? null);

        if ($number === '') {
            $check->error('required', ['column' => $this->header('employee_number')]);
        } elseif (! $employee instanceof Employee) {
            $check->error('employee_unknown', ['number' => $number]);
        } elseif ($employee->trashed() || $employee->status !== EmployeeStatus::Active) {
            $check->error('employee_inactive', ['number' => $number]);
            $employee = null;
        } elseif (! OwnRecordGuard::mayActOn($uploader, $employee, Permission::LeaveBalancesManage)) {
            $check->error($uploader->can(Permission::LeaveBalancesManage->value) ? 'own_record' : 'not_allowed');
        }

        $name = ImportText::clean($data['leave_type'] ?? null);
        $types = $name === '' ? [] : ($lookup['types'][ImportText::key($name)] ?? []);
        $type = count($types) === 1 ? $types[0] : null;

        if ($name === '') {
            $check->error('required', ['column' => $this->header('leave_type')]);
        } elseif ($types === []) {
            $check->error('leave_type_unknown', ['type' => $name]);
        } elseif (! $type instanceof LeaveType) {
            $check->error('leave_type_ambiguous', ['type' => $name]);
        } elseif (! in_array($type->balance_mode, [BalanceMode::AccrualMonthly, BalanceMode::AnnualGrant], true)) {
            $check->error('leave_type_no_balance', ['type' => $name]);
            $type = null;
        }

        $this->checkAmounts($check, $data);

        if ($asOf === null) {
            $check->error('as_of_missing');
        } elseif ($employee instanceof Employee && $asOf->lt(CarbonImmutable::parse($employee->hire_date->toDateString()))) {
            $check->error('before_hire_date', ['date' => $employee->hire_date->toDateString()]);
        }

        $key = $this->pairKey($row, $lookup);

        if ($key !== null && ($pairs[$key] ?? 0) > 1) {
            $check->error('duplicate_type');
        }

        if ($employee instanceof Employee && $type instanceof LeaveType && $asOf !== null && LeaveBalanceEntry::query()
            ->where('employee_id', $employee->id)
            ->where('leave_type_id', $type->id)
            ->where('year', $asOf->year)
            ->where('kind', LedgerKind::Opening)
            ->exists()) {
            $check->conflict('existing_opening', false, [], ['year' => $asOf->year]);
        }

        $check->finish();
    }

    /** @param  array<string, mixed>  $data */
    private function checkAmounts(RowCheck $check, array $data): void
    {
        foreach (['entitled' => true, 'carried_over' => false] as $field => $required) {
            $value = ImportText::decimal($data[$field] ?? null);

            if ($value === null && $required) {
                $check->error('required', ['column' => $this->header($field)]);
            } elseif ($value === false || ($value !== null && ! str_ends_with($value, '0'))) {
                $check->error('amount_invalid', ['column' => $this->header($field)]); // not a number ≥ 0 with at most 2 decimals
            }
        }

        $total = $this->total($data);

        if ($total !== null && Decimal::cmp($total, self::MAX_TOTAL) > 0) {
            $check->error('amount_too_large', ['max' => self::MAX_TOTAL]);
        }
    }

    /**
     * entitled + carried over, or null when either is not a valid amount.
     *
     * @param  array<string, mixed>  $data
     */
    private function total(array $data): ?string
    {
        $entitled = ImportText::decimal($data['entitled'] ?? null);
        $carried = ImportText::decimal($data['carried_over'] ?? null) ?? '0.000';

        if (! is_string($entitled) || $carried === false) {
            return null;
        }

        return Decimal::add($entitled, $carried);
    }

    /**
     * "employee|type" for the duplicate check (null when either is unknown).
     *
     * @param  array{employees: array<string, Employee>, types: array<string, list<LeaveType>>}  $lookup
     */
    private function pairKey(HrImportRow $row, array $lookup): ?string
    {
        $employee = $lookup['employees'][ImportText::key($row->data['employee_number'] ?? null)] ?? null;
        $types = $lookup['types'][ImportText::key($row->data['leave_type'] ?? null)] ?? [];

        return $employee instanceof Employee && count($types) === 1 ? $employee->id.'|'.$types[0]->id : null;
    }

    /** @return array{employees: array<string, Employee>, types: array<string, list<LeaveType>>} */
    private function lookup(): array
    {
        $employees = [];

        foreach (Employee::query()->withTrashed()->get() as $employee) {
            $employees[ImportText::key($employee->employee_number)] = $employee;
        }

        $types = [];

        foreach (LeaveType::query()->get() as $type) {
            $types[ImportText::key($type->name_ar)][] = $type;
        }

        return ['employees' => $employees, 'types' => $types];
    }

    /**
     * The rows the uploader did not skip (a skipped row never makes another one a duplicate).
     *
     * @param  list<HrImportRow>  $rows
     * @return list<HrImportRow>
     */
    private function active(array $rows): array
    {
        return array_values(array_filter($rows, fn (HrImportRow $row): bool => $row->choice !== HrImportChoice::Skip));
    }

    /** The Arabic header of a field (for messages). */
    private function header(string $field): string
    {
        $header = array_search($field, HrImportKind::OpeningBalances->columns(), true);

        return is_string($header) ? $header : $field;
    }
}
