<?php

declare(strict_types=1);

namespace Modules\Employees\Actions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Enums\EmploymentType;
use Modules\Employees\Models\Contract;
use Modules\Employees\Models\Employee;
use Modules\Employees\Models\EmployeeJobHistory;
use Modules\Employees\Services\AssignmentRules;
use Modules\Employees\Services\EmployeeNumbers;
use Modules\Identity\Actions\CreateEmployeeAccount;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Organization\Services\DepartmentRules;
use Modules\Shared\Services\OwnRecordGuard;

/**
 * Creates the employee, the first job-history period (from the hire date), the login account with a generated
 * temporary password and (W-10) the optional first contract through CreateContract, all in one transaction: any
 * refusal leaves no employee behind.
 */
final readonly class CreateEmployee
{
    public function __construct(
        private AssignmentRules $rules,
        private CreateEmployeeAccount $createAccount,
        private DepartmentRules $departments,
        private CreateContract $createContract,
        private EmployeeNumbers $numbers,
    ) {}

    /**
     * @param  array<string, mixed>  $data  validated StoreEmployeeRequest data
     * @return array{employee: Employee, user: User, temporary_password: string, contract: Contract|null}
     */
    public function handle(array $data): array
    {
        $contract = $data['contract'] ?? null;
        $data = Arr::except($data, ['contract']);

        return DB::transaction(function () use ($data, $contract): array {
            $employee = $this->record($data);
            $account = $this->createAccount->handle($employee);

            return [
                'employee' => $employee,
                'user' => $account['user'],
                'temporary_password' => $account['temporary_password'],
                'contract' => is_array($contract) ? $this->contract($employee, $contract) : null,
            ];
        });
    }

    /**
     * The same employee record, job-history period and rules, WITHOUT a login account (HR go-live import: an account
     * only when the row gives an account email; the caller creates it through CreateEmployeeAccount).
     *
     * @param  array<string, mixed>  $data  validated employee fields (no `contract`)
     */
    public function withoutAccount(array $data): Employee
    {
        return DB::transaction(fn (): Employee => $this->record(Arr::except($data, ['contract'])));
    }

    /** @param  array<string, mixed>  $data */
    private function record(array $data): Employee
    {
        // The number is the system's: given only by an import file (HR go-live), otherwise the next emp-NNNN.
        $number = $data['employee_number'] ?? null;
        $data['employee_number'] = is_string($number) && trim($number) !== '' ? trim($number) : $this->numbers->next();

        $employee = new Employee(['status' => EmployeeStatus::Active]);
        $employee->fill($data);

        $this->rules->assertActiveDepartment($employee->department_id);
        $this->rules->assertActiveJobTitle($employee->job_title_id);

        // Like H-26 (creating is like moving): nobody hires straight into a department they head
        // (or its subtree); another HR member, or the CEO / Deputy CEO, does it.
        $actor = Auth::user();
        if ($actor instanceof User) {
            try {
                $this->departments->assertNoSelfReachOverEmployee($actor, $employee->department_id, null);
            } catch (AuthorizationException) {
                throw new AuthorizationException(__('employees.self_manager_new_hire'));
            }
        }

        $employee->save();

        $actorId = Auth::id();
        EmployeeJobHistory::query()->create([
            'employee_id' => $employee->id,
            'department_id' => $employee->department_id,
            'job_title_id' => $employee->job_title_id,
            'employment_type' => $employee->employment_type,
            'started_on' => $employee->hire_date->toDateString(),
            'ended_on' => null,
            'changed_by_user_id' => is_string($actorId) ? $actorId : null,
        ]);

        return $employee;
    }

    /**
     * W-10: the first contract, with the rights and rules of POST employees/{id}/contracts (re-checked on the saved
     * employee); its validation errors are reported under `contract.*`.
     *
     * @param  array<array-key, mixed>  $block  validated `contract` data
     */
    private function contract(Employee $employee, array $block): Contract
    {
        $actor = Auth::user();

        if (! $actor instanceof User || ! OwnRecordGuard::mayActOn($actor, $employee, Permission::ContractsManage)) {
            throw new AuthorizationException;
        }

        $text = fn (string $key): ?string => isset($block[$key]) && is_scalar($block[$key]) && (string) $block[$key] !== '' ? (string) $block[$key] : null;
        $required = fn (string $key): string => $text($key) ?? throw new LogicException("The validated contract block has no {$key}.");

        try {
            return $this->createContract->handle(
                $employee,
                EmploymentType::from($required('type')),
                $required('starts_on'),
                $text('ends_on'),
                $text('notes'),
                ($block['file'] ?? null) instanceof UploadedFile ? $block['file'] : null,
                $text('salary'),
            );
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn (array $messages, string $key): array => ["contract.{$key}" => $messages])->all());
        }
    }
}
