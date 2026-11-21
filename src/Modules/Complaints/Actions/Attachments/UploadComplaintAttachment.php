<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions\Attachments;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Complaints\Enums\ComplaintAccessAction;
use Modules\Complaints\Enums\MessageAudience;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Models\ComplaintAttachment;
use Modules\Complaints\Models\ComplaintMessage;
use Modules\Complaints\Services\ComplaintAccessLogger;
use Modules\Complaints\Services\ComplaintCrypt;
use Modules\Complaints\Services\ComplaintLock;
use Modules\Identity\Models\User;
use RuntimeException;
use Throwable;

/**
 * Stores a complaint attachment ENCRYPTED on the private disk (complaint-attachments/{complaint}/{uuid}.bin): the file
 * contents are encrypted with the app key, the original name is an encrypted column, so neither disk nor database
 * access reveals them. Open complaints only; the upload is logged in the complaint access log.
 */
final readonly class UploadComplaintAttachment
{
    public const string DISK = 'local';

    public function __construct(
        private ComplaintAccessLogger $accessLog,
        private ComplaintLock $locks,
    ) {}

    public function handle(Complaint $complaint, User $uploader, ViewerRole $role, UploadedFile $file, MessageAudience $audience, ?string $messageId): ComplaintAttachment
    {
        if ($complaint->isClosed()) {
            throw ValidationException::withMessages(['file' => __('complaints.interaction.closed')]);
        }

        if ($role !== ViewerRole::Handler && $audience === MessageAudience::Internal) {
            throw ValidationException::withMessages(['audience' => __('complaints.interaction.internal_not_allowed')]);
        }

        if ($messageId !== null) {
            $message = ComplaintMessage::query()->where('complaint_id', $complaint->id)->find($messageId);

            if (! $message instanceof ComplaintMessage || $message->author_user_id !== $uploader->id || $message->audience !== $audience) {
                throw ValidationException::withMessages(['message_id' => __('complaints.interaction.invalid_message')]);
            }
        }

        $contents = file_get_contents($file->getRealPath());

        if ($contents === false) {
            throw new RuntimeException('Could not read the uploaded complaint attachment.');
        }

        $path = "complaint-attachments/{$complaint->id}/".Str::uuid7()->toString().'.bin';
        $disk = Storage::disk(self::DISK);

        if (! $disk->put($path, app(ComplaintCrypt::class)->encryptString($contents))) { // H-22
            throw new RuntimeException('Could not store the complaint attachment.');
        }

        try {
            return DB::transaction(function () use ($complaint, $uploader, $file, $audience, $messageId, $path, $contents): ComplaintAttachment {
                // Re-check under the row lock: a concurrent close or raise must not let a file slip in afterwards.
                $complaint = $this->locks->lock($complaint);
                $role = $this->locks->require($uploader, $complaint, ViewerRole::Complainant, ViewerRole::Handler);

                if ($complaint->isClosed()) {
                    throw ValidationException::withMessages(['file' => __('complaints.interaction.closed')]);
                }

                if ($role !== ViewerRole::Handler && $audience === MessageAudience::Internal) {
                    throw ValidationException::withMessages(['audience' => __('complaints.interaction.internal_not_allowed')]);
                }

                $attachment = ComplaintAttachment::query()->create([
                    'complaint_id' => $complaint->id,
                    'message_id' => $messageId,
                    'uploaded_by_user_id' => $uploader->id,
                    'audience' => $audience,
                    'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                    'path' => $path,
                    'mime_type' => $file->getMimeType() ?? 'application/octet-stream',
                    'size' => strlen($contents),
                    'created_at' => now(),
                ]);

                $this->accessLog->record($complaint, $uploader, ComplaintAccessAction::AttachmentUploaded, [
                    'attachment_id' => $attachment->id,
                    'audience' => $audience->value,
                ]);

                return $attachment;
            });
        } catch (Throwable $e) {
            $disk->delete($path);

            throw $e;
        }
    }
}
