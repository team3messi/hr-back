<?php

declare(strict_types=1);

namespace Modules\Clearance\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Modules\Clearance\Enums\ClearanceStatus;
use Modules\Clearance\Events\ClearanceCompleted;
use Modules\Clearance\Models\Clearance;
use Modules\Clearance\Models\ClearanceCertificate;
use Modules\Clearance\Services\ClearanceCertificatePdf;
use Modules\Clearance\Services\ClearanceItems;
use Modules\Documents\Models\DocumentType;
use Modules\Identity\Models\User;
use Modules\Letters\Actions\ArchiveLetterToEmployeeFile;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use RuntimeException;

/**
 * Issues the clearance certificate (§3): only while no item is pending, under the clearance row lock (every item
 * write takes the same lock); the PDF is archived in the employee file as a clearance_certificate document; a later
 * certificate supersedes the previous one, which stays (Q-CL3). The pending check is repeated after the archive, just
 * before the clearance turns complete, so nothing written meanwhile in this transaction can slip through (race).
 * Reissue: an already complete clearance gets a fresh certificate in the CURRENT print layout (it supersedes the
 * previous one, which stays); the clearance stays complete and nobody is notified again.
 */
final readonly class IssueClearanceCertificate
{
    public const string DOCUMENT_TYPE = 'clearance_certificate';

    public function __construct(
        private ClearanceItems $items,
        private ClearanceCertificatePdf $pdf,
        private ArchiveLetterToEmployeeFile $archive,
        private AuditLogger $audit,
    ) {}

    public function handle(Clearance $clearance, User $actor, bool $reissue = false): ClearanceCertificate
    {
        $certificate = DB::transaction(function () use ($clearance, $actor, $reissue): ClearanceCertificate {
            $clearance = $this->items->lock($clearance);

            if ($reissue && $clearance->status !== ClearanceStatus::Complete) {
                throw ValidationException::withMessages(['clearance' => __('clearance.not_complete')]);
            }

            if (! $reissue && $clearance->status === ClearanceStatus::Complete) {
                throw ValidationException::withMessages(['clearance' => __('clearance.already_complete')]);
            }

            $this->assertNothingPending($clearance);

            $previous = ClearanceCertificate::query()->where('clearance_id', $clearance->id)
                ->orderByDesc('issued_at')->orderByDesc('id')->first();
            $employee = $clearance->employee;
            $now = now();
            $bytes = $this->pdf->render($employee, $clearance->terminated_at, $now, $previous?->issued_at);
            $document = $this->archive->handle($employee, $this->documentTypeId(), __('clearance.certificate.title', [], 'ar'), $bytes, $actor);

            $this->assertNothingPending($clearance);

            $certificate = ClearanceCertificate::query()->create([
                'clearance_id' => $clearance->id,
                'document_id' => $document->id,
                'issued_at' => $now,
                'issued_by_user_id' => $actor->id,
                'supersedes_id' => $previous?->id,
            ]);
            if (! $reissue) {
                $clearance->forceFill(['status' => ClearanceStatus::Complete, 'completed_at' => $now, 'completed_by_user_id' => $actor->id])->save();
            }

            $this->audit->record(AuditAction::Created, $certificate, new: [
                'clearance_id' => $clearance->id, 'document_id' => $document->id, 'supersedes_id' => $previous?->id,
            ], meta: ['operation' => $reissue ? 'clearance_certificate_reissued' : 'clearance_certificate_issued'], actorUserId: $actor->id);

            if (! $reissue) {
                $id = $clearance->id;
                DB::afterCommit(fn () => Event::dispatch(new ClearanceCompleted($id)));
            }

            return $certificate;
        });

        return $certificate;
    }

    private function assertNothingPending(Clearance $clearance): void
    {
        if ($clearance->hasPendingItems()) {
            throw ValidationException::withMessages(['clearance' => __('clearance.items_pending')]);
        }
    }

    /** The system document type (seeded by migration 2026_11_22_210100 and HrContentSeeder). */
    private function documentTypeId(): string
    {
        $id = DocumentType::query()->where('code', self::DOCUMENT_TYPE)->value('id');

        return is_string($id) ? $id : throw new RuntimeException("The document type '".self::DOCUMENT_TYPE."' is not seeded.");
    }
}
