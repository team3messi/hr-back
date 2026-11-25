<?php

declare(strict_types=1);

namespace Modules\HrImports\Kinds;

use Carbon\CarbonImmutable;
use Modules\Employees\Actions\CreateContract;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Enums\EmploymentType;
use Modules\Employees\Models\Contract;
use Modules\Employees\Models\Employee;
use Modules\Employees\Services\FinancialAttributeFilter;
use Modules\HrImports\Contracts\HrImportKindHandler;
use Modules\HrImports\Enums\HrImportChoice;
use Modules\HrImports\Enums\HrImportKind;
use Modules\HrImports\Models\HrImport;
use Modules\HrImports\Models\HrImportRow;
use Modules\HrImports\Services\RowCheck;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Shared\Services\OwnRecordGuard;
use Modules\Store\Services\Import\ImportText;

/**
 * Current contracts (go-live): one row = one contract, through CreateContract and the single endpoint's rules
 * (POST employees/{employee}/contracts):
 *  - the employee by number: an ACTIVE employee (a terminated one is an error: the owner asked for current contracts);
 *  - never one's own contract (H-04, OwnRecordGuard: contracts.manage, or the executive fallback);
 *  - the type = the employment type code; dates Y-m-d; the end required for fixed_term / trainee and never before the
 *    start (S3); salary (F6, IQD) empty or 0 … 9,999,999,999.99 with up to 2 decimals; notes up to 2000 characters;
 *  - P6: a contract overlapping an existing one → needs_choice (skip only); one overlapping an EARLIER row of the file
 *    for the same employee → an error on the later row; the same contract already stored → skipped (unchanged).
 * CreateContract checks the rules again under the employee lock at confirm (all-or-nothing).
 */
final readonly class ContractsKind implements HrImportKindHandler
{
    private const array TEXT_FIELDS = ['employee_number', 'type', 'notes'];

    private const array DIGITS = ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', '٫' => '.'];

    public function __construct(
        private CreateContract $create,
        private FinancialAttributeFilter $financial,
    ) {}

    public function check(HrImport $import, array $rows, User $uploader): void
    {
        $employees = $this->employees();
        $contracts = $this->contracts();
        $earlier = []; // the file's periods so far, per employee id

        foreach ($rows as $row) {
            $check = new RowCheck($row);
            $period = $this->checkRow($check, $row, $uploader, $employees, $contracts, $earlier);

            if ($period !== null && $row->choice !== HrImportChoice::Skip) {
                $earlier[$period[0]][] = [$period[1], $period[2]];
            }

            $check->finish();
        }
    }

    public function apply(HrImport $import, array $rows, User $uploader): array
    {
        $employees = $this->employees();

        foreach ($rows as $row) {
            $data = $row->data;
            $employee = $employees[ImportText::key($data['employee_number'] ?? null)];
            $start = ImportText::date($data['starts_on'] ?? null);
            $end = ImportText::date($data['ends_on'] ?? null);
            $notes = ImportText::clean($data['notes'] ?? null);
            $salary = $this->salary($data['salary'] ?? null);

            $this->create->handle(
                $employee,
                EmploymentType::from(mb_strtolower(ImportText::clean($data['type'] ?? null))),
                $start instanceof CarbonImmutable ? $start->toDateString() : '',
                $end instanceof CarbonImmutable ? $end->toDateString() : null,
                $notes === '' ? null : $notes,
                null,
                is_string($salary) ? $salary : null,
            );
        }

        return [];
    }

    /**
     * Checks one row; returns the row's period (employee id, start, end) when its employee and dates are valid.
     *
     * @param  array<string, Employee>  $employees
     * @param  array<string, list<Contract>>  $contracts
     * @param  array<string, list<array{CarbonImmutable, CarbonImmutable|null}>>  $earlier
     * @return array{string, CarbonImmutable, CarbonImmutable|null}|null
     */
    private function checkRow(RowCheck $check, HrImportRow $row, User $uploader, array $employees, array $contracts, array $earlier): ?array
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
        $employee = null;

        if ($number === '') {
            $check->error('required', ['column' => $this->header('employee_number')]);
        } else {
            $employee = $employees[ImportText::key($number)] ?? null;

            if (! $employee instanceof Employee) {
                $check->error('employee_unknown', ['number' => $number]);
            } elseif ($employee->status === EmployeeStatus::Terminated) {
                $check->error('employee_terminated', ['number' => $number]);
                $employee = null;
            } elseif (OwnRecordGuard::same($employee->id, $uploader->employee_id)) {
                $check->error('own_contract'); // H-04
                $employee = null;
            } elseif (! OwnRecordGuard::mayActOn($uploader, $employee, Permission::ContractsManage)) {
                $check->error('not_allowed');
                $employee = null;
            }
        }

        $type = EmploymentType::tryFrom(mb_strtolower(ImportText::clean($data['type'] ?? null)));

        if (! $type instanceof EmploymentType) {
            $check->error('contract_type_invalid');
        }

        $start = ImportText::date($data['starts_on'] ?? null);
        $end = ImportText::date($data['ends_on'] ?? null);

        if (! $start instanceof CarbonImmutable) {
            $check->error('starts_on_invalid');
        }

        if ($end === false) {
            $check->error('ends_on_invalid');
        } elseif ($end === null && $type instanceof EmploymentType && $type->requiresEndDate()) {
            $check->error('ends_on_required'); // S3
        } elseif ($end instanceof CarbonImmutable && $start instanceof CarbonImmutable && $end->lt($start)) {
            $check->error('ends_before_start');
        }

        $salary = $this->salary($data['salary'] ?? null);

        if ($salary === false) {
            $check->error('salary_invalid'); // F6
        }

        if (mb_strlen(ImportText::clean($data['notes'] ?? null)) > 2000) {
            $check->error('notes_too_long');
        }

        if (! $employee instanceof Employee || ! $start instanceof CarbonImmutable || $end === false || ($end instanceof CarbonImmutable && $end->lt($start))) {
            return null;
        }

        $end = $end instanceof CarbonImmutable ? $end : null;

        foreach ($earlier[$employee->id] ?? [] as [$otherStart, $otherEnd]) {
            if (self::overlaps($start, $end, $otherStart, $otherEnd)) {
                $check->error('overlap_in_file'); // the later row of the pair

                return null;
            }
        }

        foreach ($contracts[$employee->id] ?? [] as $contract) {
            if (! self::overlaps($start, $end, $contract->starts_on->toImmutable(), $contract->ends_on?->toImmutable())) {
                continue;
            }

            // FR-HI5: `unchanged` compares the salary, so it is used only for an uploader who may see salaries (F6);
            // for anyone else every overlap is the existing_contract conflict (no salary oracle).
            if ($type instanceof EmploymentType && $salary !== false && ! $check->hasErrors()
                && $this->financial->canView($uploader, $employee->id) && $this->same($contract, $type, $start, $end, $salary)) {
                $check->unchanged('unchanged_contract');
            } else {
                $check->conflict('existing_contract', false, ['contract_id' => $contract->id], [
                    'start' => $contract->starts_on->toDateString(),
                    'end' => $contract->ends_on?->toDateString() ?? '…',
                ]);
            }

            break;
        }

        return [$employee->id, $start, $end];
    }

    /** Whether two periods share a day (a null end runs forever). */
    private static function overlaps(CarbonImmutable $start, ?CarbonImmutable $end, CarbonImmutable $otherStart, ?CarbonImmutable $otherEnd): bool
    {
        return ($otherEnd === null || $otherEnd->gte($start)) && ($end === null || $otherStart->lte($end));
    }

    /** Whether the stored contract is exactly the row (type, dates, salary): re-importing the same file changes nothing. */
    private function same(Contract $contract, EmploymentType $type, CarbonImmutable $start, ?CarbonImmutable $end, ?string $salary): bool
    {
        $stored = $contract->salary === null ? null : number_format((float) $contract->salary, 2, '.', '');
        $given = $salary === null ? null : number_format((float) $salary, 2, '.', '');

        return $contract->type === $type
            && $contract->starts_on->toDateString() === $start->toDateString()
            && $contract->ends_on?->toDateString() === $end?->toDateString()
            && $stored === $given;
    }

    /**
     * The salary (F6): null when empty, false when not 0 … 9,999,999,999.99 with up to 2 decimals.
     */
    private function salary(mixed $value): string|false|null
    {
        if (is_int($value)) {
            return $value < 0 ? false : (string) $value;
        }

        $text = is_float($value) ? (string) $value : strtr(ImportText::clean($value), self::DIGITS);

        if ($text === '') {
            return null;
        }

        return preg_match('/^\d{1,10}(\.\d{1,2})?$/', $text) === 1 ? $text : false;
    }

    /** @return array<string, Employee> employees by number key (soft-deleted ones are unknown) */
    private function employees(): array
    {
        $employees = [];

        foreach (Employee::query()->get() as $employee) {
            $employees[ImportText::key($employee->employee_number)] = $employee;
        }

        return $employees;
    }

    /** @return array<string, list<Contract>> stored contracts per employee id, by start */
    private function contracts(): array
    {
        $contracts = [];

        foreach (Contract::query()->orderBy('starts_on')->get() as $contract) {
            $contracts[$contract->employee_id][] = $contract;
        }

        return $contracts;
    }

    /** The Arabic header of a field (for messages). */
    private function header(string $field): string
    {
        $header = array_search($field, HrImportKind::Contracts->columns(), true);

        return is_string($header) ? $header : $field;
    }
}
