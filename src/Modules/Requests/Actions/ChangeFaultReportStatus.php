<?php

declare(strict_types=1);

namespace Modules\Requests\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Requests\Enums\FaultStatus;
use Modules\Requests\Events\FaultReportStatusChanged;
use Modules\Requests\Models\FaultReport;

/**
 * Moves a fault report to its next status (D10), logged in its history. Rules: only the moves allowed by
 * FaultStatus; a note is required for closed_not_fault; resolved_at is set on the final statuses. The
 * reporter is notified after commit.
 */
final class ChangeFaultReportStatus
{
    public function handle(FaultReport $report, FaultStatus $to, ?string $note, User $actor): FaultReport
    {
        DB::transaction(function () use ($report, $to, $note, $actor): void {
            // Serializes concurrent changes: the check below runs on the latest status.
            $locked = FaultReport::query()->lockForUpdate()->findOrFail($report->id);
            $from = $locked->status;

            if (! $from->canMoveTo($to)) {
                throw ValidationException::withMessages(['status' => __('requests.invalid_status_change', [
                    'from' => __($from->labelKey()),
                    'to' => __($to->labelKey()),
                ])]);
            }

            if ($to === FaultStatus::ClosedNotFault && ($note === null || trim($note) === '')) {
                throw ValidationException::withMessages(['note' => __('requests.note_required_not_fault')]);
            }

            $locked->update([
                'status' => $to,
                'status_note' => $note,
                'handled_by_user_id' => $actor->id,
                'resolved_at' => $to->isFinal() ? now() : null,
            ]);

            $locked->statusChanges()->create([
                'from_status' => $from,
                'to_status' => $to,
                'note' => $note,
                'changed_by_user_id' => $actor->id,
                'occurred_at' => now(),
            ]);

            FaultReportStatusChanged::dispatch($locked->id, $from, $to, $actor->id);
        });

        return $report->refresh()->load(['reporter', 'department', 'handledBy', 'attachments', 'statusChanges.changedBy']);
    }
}
