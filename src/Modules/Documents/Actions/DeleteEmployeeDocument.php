<?php

declare(strict_types=1);

namespace Modules\Documents\Actions;

use Illuminate\Validation\ValidationException;
use Modules\Documents\Models\DocumentType;
use Modules\Documents\Models\EmployeeDocument;

/**
 * Soft delete (logged by the audit trail); the file is kept so the document can be restored.
 * L-CL1: a document of a system type (one with a code: letters, warnings, contract letters, clearance certificates, …)
 * is an archived record and is never deleted, by anyone (422).
 */
final class DeleteEmployeeDocument
{
    public function handle(EmployeeDocument $document): void
    {
        $code = DocumentType::query()->whereKey($document->document_type_id)->value('code');

        if (is_string($code) && $code !== '') {
            throw ValidationException::withMessages(['document' => __('documents.system_type_locked')]);
        }

        $document->delete();
    }
}
