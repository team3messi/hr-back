<?php

declare(strict_types=1);

namespace Modules\Recruitment\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Recruitment\Enums\CandidateStage;
use Modules\Recruitment\Models\Candidate;
use Modules\Recruitment\Models\CandidateNote;
use Modules\Recruitment\Services\CandidateAudit;
use Modules\Shared\Enums\AuditAction;

/**
 * R7 (Q-R1), daily: 6 months after a rejection, deletes the CV file, the notes, the name, the contacts and the
 * rejection note; the anonymous record keeps the hiring department, job title, source, stage dates (events) and the
 * reason category. Written without model events, and audited with ids only, so no personal value is logged.
 */
final readonly class PurgeCandidates
{
    public function __construct(private CandidateAudit $audit) {}

    public function handle(): int
    {
        $purged = 0;

        foreach (Candidate::query()->where('stage', CandidateStage::Rejected)->whereNull('purged_at')->whereNull('converted_employee_id')
            ->where('purge_after', '<=', now())->pluck('id') as $id) {
            $file = DB::transaction(function () use ($id): ?string {
                $candidate = Candidate::query()->lockForUpdate()->find($id);

                if (! $candidate instanceof Candidate || $candidate->purged_at !== null || $candidate->stage !== CandidateStage::Rejected
                    || $candidate->purge_after === null || $candidate->purge_after->isFuture()) {
                    return null;
                }

                $file = $candidate->cv_path;
                $notes = CandidateNote::query()->where('candidate_id', $id)->delete();
                Candidate::query()->whereKey($id)->update([
                    'full_name' => null, 'phone' => null, 'email' => null, 'cv_path' => null, 'cv_original_name' => null,
                    'rejection_note' => null, 'purged_at' => now(), 'updated_at' => now(),
                ]);
                $this->audit->event(AuditAction::CandidatePurged, $candidate, ['notes_deleted' => $notes, 'cv_deleted' => $file !== null], null);

                return $file ?? '';
            });

            if ($file === null) {
                continue;
            }

            if ($file !== '') {
                Storage::disk(UploadCandidateCv::DISK)->delete($file);
            }

            Storage::disk(UploadCandidateCv::DISK)->deleteDirectory("recruitment/cv/{$id}");
            $purged++;
        }

        return $purged;
    }
}
