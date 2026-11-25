<?php

declare(strict_types=1);

namespace Modules\Documents\Actions;

use Illuminate\Support\Facades\Storage;
use Modules\Documents\Models\EmployeeDocument;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Streams the stored file and records a DocumentDownloaded audit entry. */
final readonly class StreamEmployeeDocument
{
    public function __construct(private AuditLogger $audit) {}

    public function handle(EmployeeDocument $document, ?string $actorUserId): StreamedResponse
    {
        $disk = Storage::disk(UploadEmployeeDocument::DISK);

        if (! $disk->exists($document->file_path)) {
            throw new NotFoundHttpException;
        }

        $this->audit->record(
            AuditAction::DocumentDownloaded,
            $document,
            meta: ['employee_id' => $document->employee_id, 'document_type_id' => $document->document_type_id],
            actorUserId: $actorUserId,
        );

        return $disk->download($document->file_path, $document->original_name, [
            'Content-Type' => $document->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private', // RC-02
        ]);
    }
}
