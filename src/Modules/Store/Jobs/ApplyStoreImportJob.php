<?php

declare(strict_types=1);

namespace Modules\Store\Jobs;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifier;
use Modules\Store\Actions\ApplyStoreImport;
use Modules\Store\Models\StoreImport;

/**
 * A large import's apply (D9, above StoreImport::QUEUE_ABOVE_ROWS rows). The payload is the import id only.
 * Applied → the uploader is notified (store_import_applied) with the summaries; refused by the re-validation → the
 * preview is ready again with the errors on its rows and the uploader is told so (same kind, outcome "failed").
 * L-SI1: the uploader is re-checked when the job runs (active, usable, still `store.import`); otherwise the import
 * fails with nothing written.
 */
final class ApplyStoreImportJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public readonly string $importId) {}

    public function handle(ApplyStoreImport $action, Notifier $notifier): void
    {
        $import = StoreImport::query()->find($this->importId);
        $uploader = $import === null ? null : User::query()->find($import->uploaded_by_user_id);

        if (! $import instanceof StoreImport || ! $uploader instanceof User) {
            return;
        }

        try {
            $action->handle($import, $uploader, queued: true);
        } catch (ValidationException|AuthorizationException) {
            // Refused by the re-validation (back to preview_ready, errors on the rows) or, L-SI1, the uploader may no
            // longer import (failed, nothing written): either way the uploader hears that it was not applied.
            $notifier->send([$uploader], new NotificationMessage(
                kind: 'store_import_applied',
                titleKey: 'notifications.store.import_failed.title',
                bodyKey: 'notifications.store.import_failed.body',
                params: ['file' => $import->file_name],
                subjectType: 'store_import',
                subjectId: $import->id,
                urlPath: "/store/imports/{$import->id}",
            ));
        }
    }
}
