<?php

declare(strict_types=1);

namespace Modules\Documents\Providers;

use Illuminate\Support\Facades\Gate;
use Modules\Documents\Models\DocumentType;
use Modules\Documents\Models\EmployeeDocument;
use Modules\Documents\Policies\DocumentTypePolicy;
use Modules\Documents\Policies\EmployeeDocumentPolicy;
use Modules\Shared\Providers\ModuleServiceProvider;

final class DocumentsServiceProvider extends ModuleServiceProvider
{
    public function boot(): void
    {
        parent::boot();

        Gate::policy(DocumentType::class, DocumentTypePolicy::class);
        Gate::policy(EmployeeDocument::class, EmployeeDocumentPolicy::class);
    }

    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
