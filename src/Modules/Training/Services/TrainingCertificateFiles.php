<?php

declare(strict_types=1);

namespace Modules\Training\Services;

use Illuminate\Support\Facades\Storage;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Modules\Training\Actions\SubmitTraining;
use Modules\Training\Models\Training;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * T2: the signed certificate file. The requester named in the link must still see the training (404 otherwise, the
 * same as an unknown id); the download is audited and sent nosniff / no-store.
 */
final readonly class TrainingCertificateFiles
{
    public function __construct(private TrainingAccess $access, private AuditLogger $audit) {}

    public function stream(string $trainingId, User $requester): StreamedResponse
    {
        $training = Training::query()->find($trainingId);
        $disk = Storage::disk(SubmitTraining::DISK);

        if (! $training instanceof Training || $training->certificate_path === null || ! $this->access->mayView($requester, $training) || ! $disk->exists($training->certificate_path)) {
            throw new NotFoundHttpException;
        }

        $this->audit->record(AuditAction::DocumentDownloaded, $training, meta: ['training_id' => $training->id, 'employee_id' => $training->employee_id], actorUserId: $requester->id);

        return $disk->download($training->certificate_path, $training->certificate_original_name ?? basename($training->certificate_path), [
            'Content-Type' => $disk->mimeType($training->certificate_path) ?: 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
