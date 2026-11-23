<?php

declare(strict_types=1);

namespace Modules\Correspondence\Actions;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Correspondence\Models\Correspondence;
use Modules\Correspondence\Models\CorrespondenceAttachment;
use Modules\Correspondence\Services\CorrespondenceAttachments;
use Modules\Correspondence\Services\CorrespondenceAudit;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;

/** CO7: HR or an active assignee attaches a file to an open letter, at most 10 per letter (counted under the lock). Audited. */
final readonly class AddCorrespondenceAttachment
{
    public function __construct(private CorrespondenceAttachments $files, private CorrespondenceAudit $audit) {}

    public function handle(User $user, Correspondence $letter, UploadedFile $file): CorrespondenceAttachment
    {
        return DB::transaction(function () use ($user, $letter, $file): CorrespondenceAttachment {
            $locked = Correspondence::query()->whereKey($letter->id)->lockForUpdate()->firstOrFail();

            if ($locked->isClosed()) {
                throw ValidationException::withMessages(['correspondence' => __('correspondence.closed_read_only')]);
            }

            if (CorrespondenceAttachment::query()->where('correspondence_id', $locked->id)->count() >= CorrespondenceAttachments::MAX_PER_LETTER) {
                throw ValidationException::withMessages(['file' => __('correspondence.too_many_files', ['max' => CorrespondenceAttachments::MAX_PER_LETTER])]);
            }

            $attachment = $this->files->store($locked, $file, $user);
            $this->audit->record(AuditAction::CorrespondenceAttachmentAdded, $locked, new: ['original_name' => $attachment->original_name], meta: ['attachment_id' => $attachment->id]);

            return $attachment;
        });
    }
}
