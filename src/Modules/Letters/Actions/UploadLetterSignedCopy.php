<?php

declare(strict_types=1);

namespace Modules\Letters\Actions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Requests\Contracts\HasAttachments;
use Modules\Requests\Models\RequestAttachment;
use Modules\Requests\Services\AttachmentStore;

/**
 * G1: the signed scan of an issued letter: stored as a request attachment (purpose signed_copy) and copied into the
 * employee file under the letter's document type (thank-you: visible to managers; warning: hidden).
 */
final readonly class UploadLetterSignedCopy
{
    public function __construct(private AttachmentStore $attachments) {}

    public function handle(Model&HasAttachments $letter, UploadedFile $file, User $uploader, string $documentTypeId): RequestAttachment
    {
        if ($uploader->employee_id !== null && $uploader->employee_id === $letter->attachmentOwner()->id) {
            throw ValidationException::withMessages(['file' => __('letters.warning_self')]);
        }

        $attachment = DB::transaction(function () use ($letter, $file, $uploader): RequestAttachment {
            $attachment = $this->attachments->store($letter, $file, $uploader);
            $attachment->forceFill(['purpose' => 'signed_copy'])->save();

            return $attachment;
        });

        $this->attachments->copyToEmployeeDocuments($attachment, $documentTypeId, $uploader->id, systemType: true);

        return $attachment->refresh();
    }
}
