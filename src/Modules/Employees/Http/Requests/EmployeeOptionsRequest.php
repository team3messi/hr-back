<?php

declare(strict_types=1);

namespace Modules\Employees\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Shared\Http\Requests\Concerns\HasPagination;
use RuntimeException;

/**
 * B2-2: the employee picker. HR, the CEO and the Deputy CEO (employees.view_all) and every department head; anyone
 * else 403.
 */
final class EmployeeOptionsRequest extends FormRequest
{
    use HasPagination;

    public function authorize(): bool
    {
        $user = $this->user();

        if (! $user instanceof User || ! $user->is_active) {
            return false;
        }

        return $user->can(Permission::EmployeesViewAll->value) || $this->managedHead($user) !== null;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            ...$this->paginationRules(),
            /** Matches the name (Arabic or English) or the employee number. */
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            /** 1: only the employees of the department subtree(s) you manage (the on-behalf picker). */
            'team' => ['sometimes', 'boolean'],
        ];
    }

    public function viewer(): User
    {
        $user = $this->user();

        return $user instanceof User ? $user : throw new RuntimeException('Authorized without a user.');
    }

    public function search(): ?string
    {
        $search = $this->validated('search');

        return is_string($search) && trim($search) !== '' ? trim($search) : null;
    }

    public function team(): bool
    {
        return $this->boolean('team');
    }

    /** The viewer's employee record when it manages at least one department. */
    private function managedHead(User $user): ?Employee
    {
        $employee = $user->employee;

        return $employee instanceof Employee && $employee->managedDepartments()->exists() ? $employee : null;
    }
}
