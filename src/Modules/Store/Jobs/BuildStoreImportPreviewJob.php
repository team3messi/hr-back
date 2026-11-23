<?php

declare(strict_types=1);

namespace Modules\Store\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Modules\Store\Actions\BuildStoreImportPreview;
use Modules\Store\Models\StoreImport;

/** The preview of a large workbook (D9: above StoreImport::QUEUE_ABOVE_ROWS rows); notifies the uploader when ready. */
final class BuildStoreImportPreviewJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public readonly string $importId, public readonly string $locale) {}

    public function handle(BuildStoreImportPreview $action): void
    {
        $import = StoreImport::query()->find($this->importId);

        if ($import instanceof StoreImport) {
            app()->setLocale($this->locale);
            $action->handle($import, notify: true);
        }
    }
}
