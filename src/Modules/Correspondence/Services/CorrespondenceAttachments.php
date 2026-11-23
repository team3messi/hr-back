<?php

declare(strict_types=1);

namespace Modules\Correspondence\Services;

use finfo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Modules\Correspondence\Models\Correspondence;
use Modules\Correspondence\Models\CorrespondenceAttachment;
use Modules\Identity\Models\User;
use Modules\Requests\Services\AttachmentStore;
use Modules\Shared\Http\Middleware\EnsureSignedRequesterUsable;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * A letter's files (CO7): the AttachmentStore's rules (content-checked PDF / JPG / PNG, 10 MB), private disk, stored
 * under the content-detected extension; served only through a 5-minute signed link bound to the requester and their
 * password stamp (EnsureSignedRequesterUsable), access re-checked at open, nosniff + no-store.
 */
final readonly class CorrespondenceAttachments
{
    public const int MAX_PER_LETTER = 10;

    /** The file's real type, read from its CONTENT (never the client's name or reported type). */
    private const array CONTENT_TYPES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

    /** The extension matching the file's content (PDF / JPG / PNG), or null for anything else. */
    public static function detectedExtension(UploadedFile $file): ?string
    {
        $path = $file->getRealPath();
        $type = $path === false ? false : (new finfo(FILEINFO_MIME_TYPE))->file($path);

        return is_string($type) ? (self::CONTENT_TYPES[$type] ?? null) : null;
    }

    public function store(Correspondence $letter, UploadedFile $file, User $uploadedBy): CorrespondenceAttachment
    {
        $extension = self::detectedExtension($file);

        if ($extension === null) {
            throw new RuntimeException('Unsupported or undetectable attachment type.');
        }

        $path = $file->storeAs('correspondence/'.$letter->id, Str::uuid7()->toString().'.'.$extension, AttachmentStore::DISK);

        if ($path === false) {
            throw new RuntimeException('Could not store the attachment.');
        }

        try {
            return CorrespondenceAttachment::query()->create([
                'correspondence_id' => $letter->id,
                'uploaded_by_user_id' => $uploadedBy->id,
                'path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'mime' => array_flip(self::CONTENT_TYPES)[$extension] ?? 'application/octet-stream',
                'size' => (int) $file->getSize(),
            ]);
        } catch (Throwable $e) {
            Storage::disk(AttachmentStore::DISK)->delete($path);

            throw $e;
        }
    }

    /** @return array{url: string, expires_at: string} */
    public function link(CorrespondenceAttachment $attachment, User $requester): array
    {
        $expiresAt = Carbon::now()->addMinutes(EnsureSignedRequesterUsable::LINK_MINUTES);

        return [
            'url' => URL::temporarySignedRoute('correspondence.attachments.file', $expiresAt, [
                'attachment' => $attachment->id,
                'by' => $requester->id,
                EnsureSignedRequesterUsable::STAMP_PARAMETER => EnsureSignedRequesterUsable::passwordStamp($requester),
            ]),
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }

    public function stream(CorrespondenceAttachment $attachment): StreamedResponse
    {
        $disk = Storage::disk(AttachmentStore::DISK);

        if (! $disk->exists($attachment->path)) {
            throw new NotFoundHttpException;
        }

        $response = $disk->download($attachment->path, $attachment->original_name, [
            'Content-Type' => $attachment->mime,
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
