<?php

declare(strict_types=1);

namespace Modules\Training\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Documents\Models\DocumentType;
use Modules\Documents\Models\EmployeeDocument;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Modules\Training\Enums\TrainingStatus;
use Modules\Training\Models\Training;
use Modules\Training\Services\TrainingAccess;
use Modules\Training\Services\TrainingNotifier;
use RuntimeException;
use Throwable;

/**
 * POST trainings/{id}/approve (T1, T2): HR approves a training under review (who may: TrainingAccess::mayDecide, checked
 * by the controller). The certificate is archived as an employee document of type training_certificate (a copy; T2).
 * Audited; the employee is notified after commit (T8).
 */
final readonly class ApproveTraining
{
    public const string CERTIFICATE_TYPE = 'training_certificate';

    public function __construct(private AuditLogger $audit, private TrainingNotifier $notifier) {}

    public function handle(Training $training, User $actor): Training
    {
        $copy = null;

        try {
            return DB::transaction(function () use ($training, $actor, &$copy): Training {
                $locked = TrainingAccess::lockUnderReview($training);
                $document = null;

                if ($locked->certificate_path !== null) {
                    $copy = 'employee-documents/'.$locked->employee_id.'/'.Str::uuid7()->toString().'.'.pathinfo($locked->certificate_path, PATHINFO_EXTENSION);
                    $document = $this->archive($locked, $copy, $actor);
                }

                $locked->forceFill([
                    'status' => TrainingStatus::Approved,
                    'certificate_document_id' => $document?->id,
                    'decided_by_user_id' => $actor->id,
                    'decided_at' => now(),
                ])->save();

                $this->audit->record(AuditAction::TrainingApproved, $locked, meta: [
                    'employee_id' => $locked->employee_id,
                    'certificate_document_id' => $document?->id,
                ], actorUserId: $actor->id);

                DB::afterCommit(fn () => $this->notifier->approved($locked));

                return $locked->load('employee');
            });
        } catch (Throwable $e) {
            if (is_string($copy)) {
                Storage::disk(SubmitTraining::DISK)->delete($copy);
            }

            throw $e;
        }
    }

    private function archive(Training $training, string $target, User $actor): EmployeeDocument
    {
        $type = DocumentType::query()->where('code', self::CERTIFICATE_TYPE)->firstOrFail();
        $disk = Storage::disk(SubmitTraining::DISK);
        $source = (string) $training->certificate_path;

        if (! $disk->copy($source, $target)) {
            throw new RuntimeException('Could not archive the training certificate.');
        }

        return EmployeeDocument::query()->create([
            'employee_id' => $training->employee_id,
            'document_type_id' => $type->id,
            'title' => mb_substr($training->course_name, 0, 255),
            'file_path' => $target,
            'original_name' => $training->certificate_original_name ?? basename($source),
            'mime_type' => $disk->mimeType($source) ?: 'application/octet-stream',
            'size_bytes' => $disk->size($source),
            'expires_on' => null,
            'uploaded_by_user_id' => $actor->id,
        ]);
    }
}
