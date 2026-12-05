<?php

declare(strict_types=1);

namespace Modules\Documents\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Modules\Documents\Models\EmployeeDocument;
use Modules\Documents\Policies\EmployeeDocumentPolicy;
use Modules\Documents\Services\ContractDocuments;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;

/**
 * Lists an employee's documents for the viewer. The employee and documents.view_all see every
 * type; a department manager only sees types visible to managers (financial types never).
 */
final readonly class ListEmployeeDocuments
{
    public function __construct(private EmployeeDocumentPolicy $policy) {}

    /**
     * @param  'only'|'with'|string|null  $trashed
     * @return LengthAwarePaginator<int, EmployeeDocument>
     */
    public function handle(User $viewer, Employee $employee, ?string $trashed, ?string $documentTypeId, int $perPage): LengthAwarePaginator
    {
        $query = EmployeeDocument::query()
            ->with('documentType')
            ->where('employee_id', $employee->id);

        if ($trashed === 'only') {
            $query->onlyTrashed();
        } elseif ($trashed === 'with') {
            $query->withTrashed();
        }

        if ($documentTypeId !== null) {
            $query->where('document_type_id', $documentTypeId);
        }

        // V50: contract files are listed only to who may see the contracts.
        if (! $this->policy->seesContractsOf($viewer, $employee)) {
            $query->whereHas('documentType', fn (Builder $type) => $type
                ->whereNull('code')
                ->orWhere('code', '!=', ContractDocuments::TYPE_CODE));
        }

        if (! $this->policy->seesAllDocumentsOf($viewer, $employee)) {
            $query->whereHas('documentType', fn (Builder $type) => $type
                ->where('visible_to_manager', true)
                ->where('is_financial', false));
        }

        return $query->latest()->paginate($perPage);
    }
}
