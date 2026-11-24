<?php

declare(strict_types=1);

namespace Modules\HrImports\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use Modules\HrImports\Actions\BuildHrImportPreview;
use Modules\HrImports\Enums\HrImportStatus;
use Modules\HrImports\Models\HrImport;
use Modules\HrImports\Services\HrImportAccess;
use Modules\Identity\Models\User;

/** A large import's preview (above HrImport::QUEUE_ABOVE_ROWS rows); re-checks the uploader first (L-SI1). */
final class BuildHrImportPreviewJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public readonly string $importId, public readonly string $locale) {}

    public function handle(BuildHrImportPreview $preview): void
    {
        $import = HrImport::query()->find($this->importId);
        $uploader = $import === null ? null : User::query()->find($import->uploaded_by_user_id);

        if (! $import instanceof HrImport || $import->status !== HrImportStatus::Processing) {
            return;
        }

        if (! $uploader instanceof User || ! HrImportAccess::uploaderMay($uploader)) {
            if ($import->file_path !== null) {
                Storage::disk('local')->delete($import->file_path);
            }

            $import->forceFill(['status' => HrImportStatus::Failed, 'failure' => 'uploader_forbidden', 'file_path' => null])->save();

            return;
        }

        app()->setLocale($this->locale);
        $preview->handle($import, first: true);
    }
}
