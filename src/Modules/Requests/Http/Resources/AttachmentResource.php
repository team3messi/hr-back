<?php

declare(strict_types=1);

namespace Modules\Requests\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Identity\Models\User;
use Modules\Requests\Models\RequestAttachment;
use Modules\Requests\Services\AttachmentStore;

/**
 * Attachment metadata only; the file is opened via GET attachments/{id}/download (5-minute signed link).
 * A restricted attachment (e.g. a medical report) that the viewer may not open shows only {id, restricted, view}:
 * the manager sees "attached: yes" and nothing about the file (E5).
 *
 * @mixin RequestAttachment
 */
final class AttachmentResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();

        if ($this->restricted && ! ($viewer instanceof User && app(AttachmentStore::class)->canView($viewer, $this->resource))) {
            return ['id' => $this->id, 'restricted' => true, 'view' => 'restricted'];
        }

        return [
            'id' => $this->id,
            /** full: the file's metadata; restricted: only {id, restricted, view} (the viewer may not open it). */
            'view' => 'full',
            'original_name' => $this->original_name,
            'mime_type' => $this->mime_type,
            'size_bytes' => $this->size_bytes,
            /** Restricted (e.g. medical report): only the requester, HR and Administration can open it. */
            'restricted' => $this->restricted,
            /** ISO 8601 */
            'uploaded_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
