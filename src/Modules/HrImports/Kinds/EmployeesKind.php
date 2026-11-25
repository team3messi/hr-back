<?php

declare(strict_types=1);

namespace Modules\HrImports\Kinds;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Validator;
use Modules\Employees\Actions\CreateEmployee;
use Modules\Employees\Actions\UpdateEmployee;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Enums\EmploymentType;
use Modules\Employees\Enums\Gender;
use Modules\Employees\Models\Employee;
use Modules\HrImports\Contracts\HrImportKindHandler;
use Modules\HrImports\Enums\HrImportChoice;
use Modules\HrImports\Enums\HrImportKind;
use Modules\HrImports\Models\HrImport;
use Modules\HrImports\Models\HrImportRow;
use Modules\HrImports\Services\RowCheck;
use Modules\Identity\Actions\CreateEmployeeAccount;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Identity\Rules\EmailNotTaken;
use Modules\Organization\Actions\UpdateDepartment;
use Modules\Organization\Models\Department;
use Modules\Organization\Models\JobTitle;
use Modules\Organization\Services\DepartmentRules;
use Modules\Shared\Services\OwnRecordGuard;
use Modules\Store\Services\Import\ImportText;

/**
 * Employees (go-live): one row = one employee, through the single endpoints' own actions and rules:
 *  - a new employee number → CreateEmployee (active department / job title, H-26: never into a department one heads,
 *    the first job-history period) WITHOUT an account; with an account email → CreateEmployeeAccount (temporary
 *    password, must change it, the employee role only);
 *  - an existing employee number → needs_choice: skip, or update that employee through UpdateEmployee (never one's own
 *    record, H-04);
 *  - the manager flag → UpdateDepartment (H-03: never oneself); a department that already has a head → needs_choice
 *    (skip keeps the head);
 *  - the single endpoint's validation: employee number without '@' (max 32), email free (EmailNotTaken), the same
 *    number or email twice in the file → an error on every row involved.
 * Cells: department by its code, job title by its Arabic name, gender / employment type by their codes, dates Y-m-d,
 * the manager flag yes / no (نعم / لا).
 */
final readonly class EmployeesKind implements HrImportKindHandler
{
    private const array TEXT_FIELDS = ['employee_number', 'full_name_ar', 'full_name_en', 'gender', 'department_code', 'job_title', 'employment_type', 'phone', 'email', 'account_email'];

    public function __construct(
        private CreateEmployee $create,
        private UpdateEmployee $update,
        private CreateEmployeeAccount $accounts,
        private UpdateDepartment $departments,
        private DepartmentRules $rules,
    ) {}

    public function check(HrImport $import, array $rows, User $uploader): void
    {
        $lookup = $this->lookup();
        $numbers = $this->counts($this->active($rows), 'employee_number');
        $emails = $this->counts($this->active($rows), 'email', 'account_email');
        $heads = [];

        foreach ($this->active($rows) as $row) {
            $flag = ImportText::yesNo($row->data['is_manager'] ?? null);
            $department = $lookup['departments'][ImportText::key($row->data['department_code'] ?? '')] ?? null;

            if ($flag === true && $department instanceof Department) {
                $heads[$department->id] = ($heads[$department->id] ?? 0) + 1;
            }
        }

        foreach ($rows as $row) {
            $this->checkRow(new RowCheck($row), $row, $uploader, $lookup, $numbers, $emails, $heads);
        }
    }

    public function apply(HrImport $import, array $rows, User $uploader): array
    {
        $lookup = $this->lookup();
        $accounts = [];

        foreach ($rows as $row) {
            $data = $row->data;
            $number = ImportText::clean($data['employee_number'] ?? null);
            $department = $lookup['departments'][ImportText::key($data['department_code'] ?? '')];
            $attributes = $this->attributes($data, $department, $lookup);
            $existing = $lookup['employees'][ImportText::key($number)] ?? null;

            $employee = $existing instanceof Employee
                ? $this->update->handle($existing, $attributes, null, $uploader)
                : $this->create->withoutAccount(['employee_number' => $number, 'hire_date' => $this->hireDate($data), ...$attributes]);

            $accountEmail = mb_strtolower(ImportText::clean($data['account_email'] ?? null));

            if ($accountEmail !== '') {
                $account = $this->accounts->handle($employee, $accountEmail);
                $accounts[] = ['employee_number' => $number, 'email' => $accountEmail, 'temporary_password' => $account['temporary_password']];
            }

            if (ImportText::yesNo($data['is_manager'] ?? null) === true) {
                $this->departments->handle($uploader, $department->fresh() ?? $department, ['manager_employee_id' => $employee->id]);
            }
        }

        return $accounts;
    }

    /**
     * @param  array{departments: array<string, Department>, titles: array<string, list<JobTitle>>, employees: array<string, Employee>}  $lookup
     * @param  array<string, int>  $numbers
     * @param  array<string, int>  $emails
     * @param  array<string, int>  $heads
     */
    private function checkRow(RowCheck $check, HrImportRow $row, User $uploader, array $lookup, array $numbers, array $emails, array $heads): void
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

        if (! $uploader->can(Permission::EmployeesManage->value)) {
            $check->error('not_allowed');
        }

        $number = ImportText::clean($data['employee_number'] ?? null);
        $existing = null;

        if ($number === '') {
            $check->error('required', ['column' => $this->header('employee_number')]);
        } elseif (str_contains($number, '@') || mb_strlen($number) > 32) {
            $check->error('employee_number_invalid');
        } elseif (($numbers[ImportText::key($number)] ?? 0) > 1) {
            $check->error('duplicate_number');
        } else {
            $existing = $lookup['employees'][ImportText::key($number)] ?? null;
        }

        if ($existing instanceof Employee && $this->sameAsStored($existing, $data, $lookup)) {
            $check->unchanged('unchanged_employee'); // the file repeats the stored employee: nothing to do
            $existing = null;
            $check->finish();

            return;
        }

        if ($existing instanceof Employee) {
            $check->conflict('existing_employee', true, ['employee_id' => $existing->id]);

            if ($check->updates() && ! OwnRecordGuard::mayActOn($uploader, $existing, Permission::EmployeesManage)) {
                $check->error('own_record');
            }
        }

        $name = ImportText::clean($data['full_name_ar'] ?? null);

        if ($name === '' || mb_strlen($name) > 255) {
            $check->error('required', ['column' => $this->header('full_name_ar')]);
        }

        if (Gender::tryFrom(mb_strtolower(ImportText::clean($data['gender'] ?? null))) === null) {
            $check->error('gender_invalid');
        }

        if (EmploymentType::tryFrom(mb_strtolower(ImportText::clean($data['employment_type'] ?? null))) === null) {
            $check->error('employment_type_invalid');
        }

        $department = $lookup['departments'][ImportText::key($data['department_code'] ?? '')] ?? null;

        if (! $department instanceof Department) {
            $check->error('department_unknown', ['code' => ImportText::clean($data['department_code'] ?? null)]);
        } elseif (! ($existing instanceof Employee && ! $check->updates())) {
            // H-26: nobody hires (or moves) someone into a department they head.
            try {
                $this->rules->assertNoSelfReachOverEmployee($uploader, $department->id, $existing instanceof Employee ? $existing->department_id : null);
            } catch (AuthorizationException) {
                $check->error('self_reach');
            }
        }

        $titles = $lookup['titles'][ImportText::key($data['job_title'] ?? '')] ?? [];

        if (count($titles) !== 1) {
            $check->error($titles === [] ? 'job_title_unknown' : 'job_title_ambiguous', ['title' => ImportText::clean($data['job_title'] ?? null)]);
        }

        $hire = ImportText::date($data['hire_date'] ?? null);

        if (! $existing instanceof Employee && ! $hire instanceof CarbonImmutable) {
            $check->error('hire_date_invalid');
        }

        if (mb_strlen(ImportText::clean($data['phone'] ?? null)) > 32) {
            $check->error('phone_invalid');
        }

        $this->checkEmails($check, $data, $existing, $emails, $uploader);

        $flag = ImportText::yesNo($data['is_manager'] ?? null);

        if ($flag === 'invalid') {
            $check->error('manager_flag_invalid');
        } elseif ($flag === true && ! $uploader->can(Permission::OrganizationManage->value)) {
            // FR-HI2 / H-03: appointing a head needs organization.manage, exactly like PATCH departments/{id}.
            $check->error('manager_not_allowed');
        } elseif ($flag === true && $department instanceof Department) {
            $self = $existing instanceof Employee && OwnRecordGuard::same($existing->id, $uploader->employee_id);

            if ($self) {
                $check->error('self_head'); // H-03 / G-07: nobody appoints themselves head
            } elseif (($heads[$department->id] ?? 0) > 1) {
                $check->error('duplicate_head');
            } elseif ($department->manager_employee_id !== null && ! ($existing instanceof Employee && $department->manager_employee_id === $existing->id)) {
                $check->conflict('department_head', false, ['department_id' => $department->id]);
            }
        }

        $check->finish();
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, int>  $emails
     */
    private function checkEmails(RowCheck $check, array $data, ?Employee $existing, array $emails, User $uploader): void
    {
        $email = mb_strtolower(ImportText::clean($data['email'] ?? null));
        $account = mb_strtolower(ImportText::clean($data['account_email'] ?? null));
        $ignoreUser = $existing?->user?->id;

        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $check->error('email_invalid', ['column' => $this->header('email')]);
        } elseif (($emails[$email] ?? 0) > 1) {
            $check->error('duplicate_email', ['column' => $this->header('email')]);
        } elseif (! $this->emailFree($email, $ignoreUser, $existing?->id)) {
            $check->error('email_taken', ['column' => $this->header('email')]);
        }

        if ($account === '') {
            return;
        }

        if (! $uploader->can(Permission::AccountsManage->value)) {
            // FR-HI3: a login account (new or existing employee) needs accounts.manage (sensitive).
            $check->error('account_not_allowed');
        } elseif (filter_var($account, FILTER_VALIDATE_EMAIL) === false) {
            $check->error('email_invalid', ['column' => $this->header('account_email')]);
        } elseif ($existing instanceof Employee && ($existing->trashed() || $existing->status === EmployeeStatus::Terminated)) {
            // FR-HI1: a terminated (or deleted) employee never gets an active login account.
            $check->error('account_employee_terminated');
        } elseif ($existing instanceof Employee && $existing->user !== null) {
            $check->error('account_exists');
        } elseif ($account !== $email && ($emails[$account] ?? 0) > 1) {
            $check->error('duplicate_email', ['column' => $this->header('account_email')]);
        } elseif (! $this->emailFree($account, null, $account === $email ? $existing?->id : null)) {
            $check->error('email_taken', ['column' => $this->header('account_email')]);
        }
    }

    /**
     * True when the row names an existing employee with exactly the stored values, no new account and no head change.
     *
     * @param  array<string, mixed>  $data
     * @param  array{departments: array<string, Department>, titles: array<string, list<JobTitle>>, employees: array<string, Employee>}  $lookup
     */
    private function sameAsStored(Employee $employee, array $data, array $lookup): bool
    {
        $department = $lookup['departments'][ImportText::key($data['department_code'] ?? '')] ?? null;
        $titles = $lookup['titles'][ImportText::key($data['job_title'] ?? '')] ?? [];

        if (! $department instanceof Department || count($titles) !== 1 || ImportText::clean($data['account_email'] ?? null) !== ''
            || (ImportText::yesNo($data['is_manager'] ?? null) === true && $department->manager_employee_id !== $employee->id)) {
            return false;
        }

        $text = fn (string $field): string => ImportText::clean($data[$field] ?? null);

        return $text('full_name_ar') === $employee->full_name_ar
            && $text('full_name_en') === (string) $employee->full_name_en
            && mb_strtolower($text('gender')) === $employee->gender->value
            && $department->id === $employee->department_id
            && $titles[0]->id === $employee->job_title_id
            && mb_strtolower($text('employment_type')) === $employee->employment_type->value
            && $text('phone') === (string) $employee->phone
            && mb_strtolower($text('email')) === mb_strtolower((string) $employee->email);
    }

    private function emailFree(string $email, ?string $ignoreUserId, ?string $ignoreEmployeeId): bool
    {
        return Validator::make(['email' => $email], ['email' => [new EmailNotTaken($ignoreUserId, $ignoreEmployeeId)]])->passes();
    }

    /**
     * The employee fields of a row (new or update), resolved to ids.
     *
     * @param  array<string, mixed>  $data
     * @param  array{departments: array<string, Department>, titles: array<string, list<JobTitle>>, employees: array<string, Employee>}  $lookup
     * @return array<string, mixed>
     */
    private function attributes(array $data, Department $department, array $lookup): array
    {
        $english = ImportText::clean($data['full_name_en'] ?? null);
        $phone = ImportText::clean($data['phone'] ?? null);

        return [
            'full_name_ar' => ImportText::clean($data['full_name_ar'] ?? null),
            'full_name_en' => $english === '' ? null : $english,
            'gender' => Gender::from(mb_strtolower(ImportText::clean($data['gender'] ?? null))),
            'department_id' => $department->id,
            'job_title_id' => $lookup['titles'][ImportText::key($data['job_title'] ?? '')][0]->id,
            'employment_type' => EmploymentType::from(mb_strtolower(ImportText::clean($data['employment_type'] ?? null))),
            'phone' => $phone === '' ? null : $phone,
            'email' => mb_strtolower(ImportText::clean($data['email'] ?? null)),
        ];
    }

    /** @param  array<string, mixed>  $data */
    private function hireDate(array $data): string
    {
        $date = ImportText::date($data['hire_date'] ?? null);

        return $date instanceof CarbonImmutable ? $date->toDateString() : '';
    }

    /** @return array{departments: array<string, Department>, titles: array<string, list<JobTitle>>, employees: array<string, Employee>} */
    private function lookup(): array
    {
        $departments = [];

        foreach (Department::query()->where('is_active', true)->get() as $department) {
            $departments[ImportText::key($department->code)] = $department;
        }

        $titles = [];

        foreach (JobTitle::query()->get() as $title) {
            $titles[ImportText::key($title->name_ar)][] = $title;
        }

        $employees = [];

        foreach (Employee::query()->withTrashed()->with('user')->get() as $employee) {
            $employees[ImportText::key($employee->employee_number)] = $employee;
        }

        return ['departments' => $departments, 'titles' => $titles, 'employees' => $employees];
    }

    /**
     * How often each (lower-cased) value of the given fields appears in the file.
     *
     * @param  list<HrImportRow>  $rows
     * @return array<string, int>
     */
    private function counts(array $rows, string ...$fields): array
    {
        $counts = [];

        foreach ($rows as $row) {
            $seen = [];

            foreach ($fields as $field) {
                $value = $field === 'employee_number' ? ImportText::key($row->data[$field] ?? null) : mb_strtolower(ImportText::clean($row->data[$field] ?? null));

                if ($value !== '' && ! isset($seen[$value])) {
                    $seen[$value] = true;
                    $counts[$value] = ($counts[$value] ?? 0) + 1;
                }
            }
        }

        return $counts;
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
        $header = array_search($field, HrImportKind::Employees->columns(), true);

        return is_string($header) ? $header : $field;
    }
}
