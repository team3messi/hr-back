<?php

declare(strict_types=1);

namespace Modules\Requests\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Documents\Models\DocumentType;
use Modules\Documents\Models\EmployeeDocument;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Requests\Contracts\HasAttachments;
use Modules\Requests\Models\RequestAttachment;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Http\Middleware\EnsureSignedRequesterUsable;
use Modules\Shared\Services\AuditLogger;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Request attachments on the private disk (fault report photos, medical reports, ...), used by every
 * request type through the HasAttachments contract.
 *
 *  - Files are stored under request-attachments/{attachable_id}/ with the extension detected from the
 *    content (never the client's file name), and served with X-Content-Type-Options: nosniff.
 *  - Downloads go through 5-minute signed links {"url", "expires_at"} and are audited (document_downloaded).
 *  - Restricted attachments (D6/E5, e.g. medical reports) can be opened only by the requester and by users
 *    with leave.view_all or requests.view_all (HR, Administration), never by department managers. Other
 *    attachments follow the attachable's own visibility.
 *  - D5: copyToEmployeeDocuments() copies a file into the requester's employee documents (never a restricted
 *    file into a manager-visible document type).
 */
final readonly class AttachmentStore
{
    public const string DISK = 'local';

    public const int URL_MINUTES = EnsureSignedRequesterUsable::LINK_MINUTES;

    public const int MAX_KILOBYTES = 10240;

    /** Default allowed types (PDF, JPG, PNG). */
    public const array MIMES = ['pdf', 'jpg', 'jpeg', 'png'];

    /** Image-only types (e.g. fault report photos). */
    public const array IMAGE_MIMES = ['jpg', 'jpeg', 'png'];

    public function __construct(private AuditLogger $audit) {}

    /**
     * Validation rules for one uploaded attachment, for FormRequests.
     *
     * @param  list<string>  $mimes
     * @return list<string>
     */
    public static function rules(array $mimes = self::MIMES): array
    {
        return ['file', 'mimes:'.implode(',', $mimes), 'max:'.self::MAX_KILOBYTES];
    }

    /**
     * Stores the file and records it on the attachable. The file is deleted again if the record cannot be
     * written. Call inside the caller's transaction when the attachable is created in the same operation.
     */
    public function store(Model&HasAttachments $attachable, UploadedFile $file, ?User $uploadedBy, bool $restricted = false): RequestAttachment
    {
        $extension = $file->extension();

        if ($extension === null || ! in_array(strtolower($extension), self::MIMES, true)) {
            throw new RuntimeException('Unsupported or undetectable attachment type.');
        }

        $directory = 'request-attachments/'.$attachable->getKey();
        $path = $file->storeAs($directory, Str::uuid7()->toString().'.'.strtolower($extension), self::DISK);

        if ($path === false) {
            throw new RuntimeException('Could not store the attachment.');
        }

        try {
            return $attachable->attachments()->create([
                'file_path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getMimeType() ?? 'application/octet-stream',
                'size_bytes' => $file->getSize(),
                'restricted' => $restricted,
                'uploaded_by_user_id' => $uploadedBy?->id,
            ]);
        } catch (Throwable $e) {
            Storage::disk(self::DISK)->delete($path);

            throw $e;
        }
    }

    /** Whether $user may open the attachment (see the class rules). */
    public function canView(User $user, RequestAttachment $attachment): bool
    {
        $attachable = $attachment->attachable;

        if (! $attachable instanceof HasAttachments) {
            return false;
        }

        if ($attachment->restricted) {
            return $user->employee_id === $attachable->attachmentOwner()->id
                || $user->can(Permission::LeaveViewAll->value)
                || $user->can(Permission::RequestsViewAll->value);
        }

        return $attachable->attachmentsVisibleTo($user);
    }

    /**
     * A 5-minute signed URL to the file route. The requester is part of the signed parameters so the
     * download is audited against them. Check canView() first.
     *
     * @return array{url: string, expires_at: string}
     */
    public function downloadLink(RequestAttachment $attachment, User $requester): array
    {
        $expiresAt = Carbon::now()->addMinutes(self::URL_MINUTES);

        return [
            'url' => URL::temporarySignedRoute('attachments.file', $expiresAt, ['attachment' => $attachment->id, 'by' => $requester->id, EnsureSignedRequesterUsable::STAMP_PARAMETER => EnsureSignedRequesterUsable::passwordStamp($requester)]),
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }

    /** Streams the file (nosniff, no-store) and audits the download. */
    public function stream(RequestAttachment $attachment, ?string $actorUserId): StreamedResponse
    {
        $disk = Storage::disk(self::DISK);

        if (! $disk->exists($attachment->file_path)) {
            throw new NotFoundHttpException;
        }

        $this->audit->record(
            AuditAction::DocumentDownloaded,
            $attachment,
            meta: [
                'attachable_type' => $attachment->attachable_type,
                'attachable_id' => $attachment->attachable_id,
                'restricted' => $attachment->restricted,
            ],
            actorUserId: $actorUserId,
        );

        return $disk->download($attachment->file_path, $attachment->original_name, [
            'Content-Type' => $attachment->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private', // RC-02: never kept on a shared PC's disk (restricted medical files too)
        ]);
    }

    /**
     * D5: copies the file into the requester's employee documents with the given document type and links the
     * new document (employee_document_id). Idempotent, also under concurrency: the attachment row is locked and
     * re-checked, and an attachment already copied returns its document. A restricted file (medical, D6/E5) is
     * never copied into a document type that department managers can see (422). A system (coded) type only when the
     * caller is the application's own flow for that type ($systemType, e.g. a letter's signed copy); otherwise 422
     * `document_type_id` (#14 / L-DOC1).
     */
    public function copyToEmployeeDocuments(RequestAttachment $attachment, string $documentTypeId, ?string $copiedByUserId, bool $systemType = false): EmployeeDocument
    {
        $existing = $this->copiedDocument($attachment);

        if ($existing instanceof EmployeeDocument) {
            return $existing;
        }

        $type = DocumentType::query()->findOrFail($documentTypeId);

        if (! $systemType && $type->code !== null) {
            throw ValidationException::withMessages(['document_type_id' => __('documents.system_type')]);
        }

        if ($attachment->restricted && $type->isVisibleToManager()) {
            throw ValidationException::withMessages(['document_type_id' => __('requests.restricted_copy_visible')]);
        }

        $attachable = $attachment->attachable;

        if (! $attachable instanceof HasAttachments) {
            throw new RuntimeException('The attachment no longer belongs to a request.');
        }

        $employee = $attachable->attachmentOwner();
        $disk = Storage::disk(self::DISK);
        $target = "employee-documents/{$employee->id}/".Str::uuid7()->toString().'.'.pathinfo($attachment->file_path, PATHINFO_EXTENSION);

        if (! $disk->copy($attachment->file_path, $target)) {
            throw new RuntimeException('Could not copy the attachment into the employee documents.');
        }

        try {
            $document = DB::transaction(function () use ($attachment, $type, $copiedByUserId, $employee, $target): EmployeeDocument {
                $locked = RequestAttachment::query()->lockForUpdate()->findOrFail($attachment->id);
                $alreadyCopied = $this->copiedDocument($locked);

                if ($alreadyCopied instanceof EmployeeDocument) {
                    return $alreadyCopied;
                }

                $document = EmployeeDocument::query()->create([
                    'employee_id' => $employee->id,
                    'document_type_id' => $type->id,
                    'title' => null,
                    'file_path' => $target,
                    'original_name' => $locked->original_name,
                    'mime_type' => $locked->mime_type,
                    'size_bytes' => $locked->size_bytes,
                    'expires_on' => null,
                    'uploaded_by_user_id' => $copiedByUserId,
                ]);

                $locked->update(['employee_document_id' => $document->id]);

                return $document;
            });
        } catch (Throwable $e) {
            $disk->delete($target);

            throw $e;
        }

        if ($document->file_path !== $target) {
            $disk->delete($target); // a concurrent copy won: drop ours
        }

        $attachment->refresh();

        return $document;
    }

    private function copiedDocument(RequestAttachment $attachment): ?EmployeeDocument
    {
        return $attachment->employee_document_id === null
            ? null
            : EmployeeDocument::query()->withTrashed()->find($attachment->employee_document_id);
    }
}
