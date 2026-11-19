<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Models\ComplaintAttachment;

/**
 * Attachment metadata (the file itself only through a signed download link). Like messages, the uploader is
 * `complainant` or `handler` for the complainant; handlers also get the uploader's user id.
 *
 * @mixin ComplaintAttachment
 */
final class ComplaintAttachmentResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $isHandlerView = $request->attributes->get(ComplaintMessageResource::VIEWER_ROLE) === ViewerRole::Handler;

        return [
            'id' => $this->id,
            'message_id' => $this->message_id,
            /** shared | internal */
            'audience' => $this->audience->value,
            'original_name' => $this->original_name,
            'mime_type' => $this->mime_type,
            'size_bytes' => $this->size,
            /** complainant | handler */
            'uploaded_by_role' => $this->uploaded_by_user_id === $request->attributes->get(ComplaintMessageResource::SUBMITTED_BY) ? 'complainant' : 'handler',
            /** Handlers only. */
            'uploaded_by_user_id' => $this->when($isHandlerView, $this->uploaded_by_user_id),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
