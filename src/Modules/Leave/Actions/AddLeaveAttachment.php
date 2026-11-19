<?php

declare(strict_types=1);

namespace Modules\Leave\Actions;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Leave\Enums\LeaveRequestStatus;
use Modules\Leave\Models\LeaveRequest;
use Modules\Requests\Models\RequestAttachment;
use Modules\Requests\Services\AttachmentStore;
use Throwable;

/**
 * Adds a supporting document after submission (E5: e.g. the medical report). Restricted per leave type.
 * Only while the request is pending or approved; who may upload is checked by the policy. When it is added
 * to approved HR-recorded or approved leave of a type with a document type, it is copied there too (D5).
 */
final readonly class AddLeaveAttachment
{
    public function __construct(private AttachmentStore $attachments) {}

    public function handle(LeaveRequest $request, UploadedFile $file, User $user): RequestAttachment
    {
        if (! in_array($request->status, [LeaveRequestStatus::Pending, LeaveRequestStatus::Approved], true)) {
            throw ValidationException::withMessages(['request' => __('leave.attachment_closed')]);
        }

        $storedPath = null;

        try {
            return DB::transaction(function () use ($request, $file, $user, &$storedPath): RequestAttachment {
                $attachment = $this->attachments->store($request, $file, $user, $request->leaveType->attachment_restricted);
                $storedPath = $attachment->file_path;
                $documentTypeId = $request->leaveType->attachment_document_type_id;

                if ($request->status === LeaveRequestStatus::Approved && $documentTypeId !== null) {
                    $this->attachments->copyToEmployeeDocuments($attachment, $documentTypeId, $user->id);
                }

                return $attachment;
            });
        } catch (Throwable $e) {
            if ($storedPath !== null) {
                Storage::disk(AttachmentStore::DISK)->delete($storedPath);
            }

            throw $e;
        }
    }
}
