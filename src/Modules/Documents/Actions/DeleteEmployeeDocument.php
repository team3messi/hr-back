<?php

declare(strict_types=1);

namespace Modules\Documents\Actions;

use Modules\Documents\Models\EmployeeDocument;

/** Soft delete (logged by the audit trail); the file is kept so the document can be restored. */
final class DeleteEmployeeDocument
{
    public function handle(EmployeeDocument $document): void
    {
        $document->delete();
    }
}
