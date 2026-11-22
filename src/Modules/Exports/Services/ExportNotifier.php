<?php

declare(strict_types=1);

namespace Modules\Exports\Services;

use Illuminate\Support\Str;
use Modules\Exports\Models\Export;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifications\InAppNotification;

/**
 * "Your export is ready / failed" (§6 item 6): in-app (and so push) to the requester only, never emailed (no download
 * links in mailboxes); no exported data and no link in the payload (the app opens its exports page).
 */
final class ExportNotifier
{
    public function ready(Export $export): void
    {
        $this->send($export, 'export_ready', 'exports.notifications.ready');
    }

    public function failed(Export $export): void
    {
        $this->send($export, 'export_failed', 'exports.notifications.failed');
    }

    private function send(Export $export, string $kind, string $key): void
    {
        $user = $export->user;

        if (! $user->is_active) {
            return;
        }

        $notification = new InAppNotification(new NotificationMessage(
            kind: $kind,
            titleKey: $key.'_title',
            bodyKey: $key.'_body',
            translatedParams: ['list' => 'exports.lists.'.$export->list_key->value],
            subjectType: 'export',
            subjectId: $export->id,
            urlPath: '/exports',
        ));
        $notification->id = Str::uuid7()->toString();
        $user->notify($notification);
    }
}
