<?php

declare(strict_types=1);

namespace Modules\Store\Services\Import;

use Illuminate\Support\Str;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifications\InAppNotification;
use Modules\Store\Models\StoreImport;

/** "Your import preview is ready" (D9, queued path): in-app (and push) to the uploader only; no row data in the payload. */
final class StoreImportNotifier
{
    public function previewReady(StoreImport $import): void
    {
        $user = $import->uploader;

        if (! $user->is_active) {
            return;
        }

        $notification = new InAppNotification(new NotificationMessage(
            kind: 'store_import_preview_ready',
            titleKey: 'store_import.notifications.preview_ready_title',
            bodyKey: 'store_import.notifications.preview_ready_body',
            params: ['file' => $import->file_name],
            subjectType: 'store_import',
            subjectId: $import->id,
            urlPath: '/store/imports/'.$import->id,
        ));
        $notification->id = Str::uuid7()->toString();
        $user->notify($notification);
    }
}
