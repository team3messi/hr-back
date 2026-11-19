<?php

declare(strict_types=1);

namespace Modules\Documents\Http\Requests;

use Illuminate\Support\Facades\Gate;
use Modules\Documents\Models\EmployeeDocument;

final class ListEmployeeDocumentsRequest extends ListRequest
{
    public function authorize(): bool
    {
        if (! Gate::allows('viewAny', [EmployeeDocument::class, $this->route('employee')])) {
            return false;
        }

        return ! $this->has('trashed') || Gate::allows('viewTrashed', EmployeeDocument::class);
    }

    protected function filterRules(): array
    {
        return [
            /** Soft-deleted documents: `only` = deleted only, `with` = all. Requires `documents.manage`. */
            'trashed' => ['sometimes', 'in:only,with'],
            'document_type_id' => ['sometimes', 'uuid'],
        ];
    }

    public function trashed(): ?string
    {
        return $this->has('trashed') ? $this->string('trashed')->toString() : null;
    }

    public function documentTypeId(): ?string
    {
        return $this->has('document_type_id') ? $this->string('document_type_id')->toString() : null;
    }
}
