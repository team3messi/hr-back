<?php

declare(strict_types=1);

namespace Modules\Documents\Policies;

use Modules\Documents\Models\EmployeeDocument;
use Modules\Documents\Services\ContractDocuments;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;

/**
 * Who may see an employee's documents: the employee (all own documents), documents.view_all
 * (hr, administration), or the employee's department manager (whole subtree), who only sees
 * documents whose type is visible to managers (never financial types).
 * Upload, delete, restore and viewing deleted documents: documents.manage (hr).
 */
final class EmployeeDocumentPolicy
{
    public function viewAny(User $user, Employee $employee): bool
    {
        return $this->seesAllDocumentsOf($user, $employee) || $this->isManagerOf($user, $employee);
    }

    /** Refused when the employee record is soft-deleted (the relation resolves to null). */
    public function view(User $user, EmployeeDocument $document): bool
    {
        $employee = $document->employee;

        if (! $employee instanceof Employee) {
            return false;
        }

        // V50: a contract file follows contract access (the employee and contracts.view_all), not document access.
        if ($document->documentType->code === ContractDocuments::TYPE_CODE && ! $this->seesContractsOf($user, $employee)) {
            return false;
        }

        if ($this->seesAllDocumentsOf($user, $employee)) {
            return true;
        }

        return $this->isManagerOf($user, $employee) && $document->documentType->isVisibleToManager();
    }

    public function create(User $user, Employee $employee): bool
    {
        return $user->can(Permission::DocumentsManage->value);
    }

    public function delete(User $user, EmployeeDocument $document): bool
    {
        return $user->can(Permission::DocumentsManage->value);
    }

    public function restore(User $user, EmployeeDocument $document): bool
    {
        return $user->can(Permission::DocumentsManage->value);
    }

    /** Listing soft-deleted documents (to restore them). */
    public function viewTrashed(User $user): bool
    {
        return $user->can(Permission::DocumentsManage->value);
    }

    /** The employee themself or contracts.view_all (as ContractPolicy). */
    public function seesContractsOf(User $user, Employee $employee): bool
    {
        return $user->employee_id === $employee->id || $user->can(Permission::ContractsViewAll->value);
    }

    /** Own record or documents.view_all: every document type, no manager filter. */
    public function seesAllDocumentsOf(User $user, Employee $employee): bool
    {
        return $user->employee_id === $employee->id || $user->can(Permission::DocumentsViewAll->value);
    }

    private function isManagerOf(User $user, Employee $employee): bool
    {
        return $user->employee?->isManagerOf($employee) ?? false;
    }
}
