<?php

declare(strict_types=1);

namespace Modules\Notifications\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Notifications\DatabaseNotification;

/**
 * An in-app notification. Title and body are already in the recipient's language (E7).
 *
 * @mixin DatabaseNotification
 */
final class NotificationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $data = $this->data;

        return [
            'id' => $this->id,
            /** What happened, e.g. fault_report.submitted, fault_report.status_changed. */
            'kind' => $data['kind'] ?? $this->type,
            'title' => $data['title'] ?? null,
            'body' => $data['body'] ?? null,
            /** What it is about, e.g. fault_report (null when not about a record). */
            'subject_type' => $data['subject_type'] ?? null,
            'subject_id' => $data['subject_id'] ?? null,
            /** hr-front path to open, e.g. /fault-reports/{id}. */
            'url_path' => $data['url_path'] ?? null,
            /** ISO 8601; null = unread. */
            'read_at' => $this->read_at?->toIso8601String(),
            /** ISO 8601 */
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
