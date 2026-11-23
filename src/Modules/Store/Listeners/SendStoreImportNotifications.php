<?php

declare(strict_types=1);

namespace Modules\Store\Listeners;

use Illuminate\Database\Eloquent\Builder;
use Modules\Custody\Models\CustodyRecord;
use Modules\Custody\Services\CustodyRecords;
use Modules\Identity\Models\User;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifier;
use Modules\Store\Events\StoreImportApplied;
use Modules\Store\Models\StoreImport;
use Modules\Store\Services\Decimal;

/**
 * D3: after an import is applied, ONE `custody_import_summary` per recipient listing only the custody imported in
 * their name (count and the items; the dispute window is 14 days): personal custody → the holder, department custody → the
 * department head. A queued apply also tells the uploader (`store_import_applied`).
 */
final readonly class SendStoreImportNotifications
{
    /** Days a recipient has to dispute imported custody (D3). */
    public const int DISPUTE_DAYS = 14;

    public function __construct(private Notifier $notifier) {}

    public function handle(StoreImportApplied $event): void
    {
        $import = StoreImport::query()->find($event->importId);

        if (! $import instanceof StoreImport) {
            return;
        }

        $records = CustodyRecord::query()
            ->whereHas('handoverLine.handover', fn (Builder $query) => $query->where('store_import_id', $import->id))
            ->with(['item', 'holderEmployee.user', 'holderDepartment.manager.user'])
            ->orderBy('opened_at')->orderBy('id')
            ->get();

        /** @var array<string, array{user: User, count: int, ar: list<string>, en: list<string>}> $recipients */
        $recipients = [];

        foreach ($records as $record) {
            $user = $record->holderEmployee !== null ? $record->holderEmployee->user : $record->holderDepartment?->manager?->user;

            if (! $user instanceof User) {
                continue;
            }

            $quantity = Decimal::display(CustodyRecords::decimal($record->quantity));
            $recipients[$user->id] ??= ['user' => $user, 'count' => 0, 'ar' => [], 'en' => []];
            $recipients[$user->id]['count']++;
            $recipients[$user->id]['ar'][] = "{$record->item->name_ar} × {$quantity}";
            $recipients[$user->id]['en'][] = ($record->item->name_en ?? $record->item->name_ar)." × {$quantity}";
        }

        $until = ($import->applied_at ?? now())->copy()->addDays(self::DISPUTE_DAYS)->toDateString();

        foreach ($recipients as $recipient) {
            $this->notifier->send([$recipient['user']], new NotificationMessage(
                kind: 'custody_import_summary',
                titleKey: 'notifications.store.custody_import_summary.title',
                bodyKey: 'notifications.store.custody_import_summary.body',
                params: ['count' => $recipient['count'], 'until' => $until],
                localizedParams: ['items' => ['ar' => implode('، ', $recipient['ar']), 'en' => implode(', ', $recipient['en'])]],
                subjectType: 'store_import',
                subjectId: $import->id,
                urlPath: "/custody/imported/{$import->id}",
            ));
        }

        if ($event->queued) {
            $uploader = User::query()->find($import->uploaded_by_user_id);

            if ($uploader instanceof User) {
                $this->notifier->send([$uploader], new NotificationMessage(
                    kind: 'store_import_applied',
                    titleKey: 'notifications.store.import_applied.title',
                    bodyKey: 'notifications.store.import_applied.body',
                    params: ['file' => $import->file_name],
                    subjectType: 'store_import',
                    subjectId: $import->id,
                    urlPath: "/store/imports/{$import->id}",
                ));
            }
        }
    }
}
