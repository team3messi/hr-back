<?php

declare(strict_types=1);

namespace Modules\Recruitment\Actions;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Recruitment\Models\Candidate;
use Modules\Recruitment\Services\CandidateAudit;
use Modules\Shared\Enums\AuditAction;
use Throwable;

/**
 * R4: HR stores the candidate's CV (a checked PDF) on the private disk; it replaces the previous file (deleted after
 * the commit). Not on a converted or purged candidate.
 */
final readonly class UploadCandidateCv
{
    public const string DISK = 'local';

    public function __construct(private CandidateAudit $audit) {}

    public function handle(Candidate $candidate, UploadedFile $file, User $actor): Candidate
    {
        $path = Storage::disk(self::DISK)->putFileAs("recruitment/cv/{$candidate->id}", $file, Str::uuid7()->toString().'.pdf');

        if (! is_string($path)) {
            throw new \RuntimeException('The CV could not be stored.');
        }

        try {
            return DB::transaction(function () use ($candidate, $file, $actor, $path): Candidate {
                $locked = Candidate::query()->lockForUpdate()->findOrFail($candidate->id);

                if ($locked->isReadOnly()) {
                    throw ValidationException::withMessages(['candidate' => __('recruitment.read_only')]);
                }

                $previous = $locked->cv_path;
                $locked->update(['cv_path' => $path, 'cv_original_name' => mb_substr($file->getClientOriginalName(), 0, 255)]);
                $this->audit->event(AuditAction::CandidateCvUploaded, $locked, ['size' => $file->getSize()], $actor->id);

                if ($previous !== null) {
                    DB::afterCommit(fn () => Storage::disk(self::DISK)->delete($previous));
                }

                return $locked;
            });
        } catch (Throwable $e) {
            Storage::disk(self::DISK)->delete($path);

            throw $e;
        }
    }
}
