<?php

declare(strict_types=1);

namespace Modules\Custody\Services;

use Modules\Custody\Models\CustodyImportDispute;
use Modules\Identity\Models\User;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifier;

/**
 * Imported-custody dispute notifications (D4), both ways: a new dispute → the users who may decide it (never the
 * importer, the submitter or the holder); a decision → the submitter and the holder employee. The submitter's name and
 * the number of lines only.
 */
final readonly class ImportDisputeNotifier
{
    public function __construct(private Notifier $notifier, private ImportDisputeAccess $access) {}

    public function submitted(string $disputeId): void
    {
        $dispute = CustodyImportDispute::query()->with('submittedBy.employee')->withCount('lines')->find($disputeId);

        if (! $dispute instanceof CustodyImportDispute) {
            return;
        }

        $this->notifier->send($this->access->deciders($dispute), $this->message($dispute, 'custody_import_dispute_submitted'));
    }

    public function decided(string $disputeId): void
    {
        $dispute = CustodyImportDispute::query()->with(['submittedBy.employee', 'employee.user'])->withCount('lines')->find($disputeId);

        if (! $dispute instanceof CustodyImportDispute) {
            return;
        }

        $recipients = array_filter([$dispute->submittedBy, $dispute->employee?->user], fn (?User $u): bool => $u instanceof User);

        $this->notifier->send($recipients, $this->message($dispute, 'custody_import_dispute_'.$dispute->status->value));
    }

    private function message(CustodyImportDispute $dispute, string $kind): NotificationMessage
    {
        $employee = $dispute->submittedBy->employee;
        $count = $dispute->getAttribute('lines_count');

        return new NotificationMessage(
            kind: $kind,
            titleKey: "custody.import_disputes.notifications.{$kind}.title",
            bodyKey: "custody.import_disputes.notifications.{$kind}.body",
            params: ['lines' => is_int($count) ? $count : 0],
            localizedParams: ['submitter' => ['ar' => $employee !== null ? $employee->full_name_ar : $dispute->submittedBy->name, 'en' => $employee?->full_name_en]],
            subjectType: 'custody_import_dispute',
            subjectId: $dispute->id,
            urlPath: '/custody/import-disputes/'.$dispute->id,
        );
    }
}
