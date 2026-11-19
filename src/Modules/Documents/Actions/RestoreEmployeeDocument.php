<?php

declare(strict_types=1);

namespace Modules\Documents\Actions;

use Modules\Documents\Models\EmployeeDocument;

final class RestoreEmployeeDocument
{
    public function handle(EmployeeDocument $document): EmployeeDocument
    {
        if ($document->trashed()) {
            $document->restore();
        }

        return $document->load('documentType');
    }
}
