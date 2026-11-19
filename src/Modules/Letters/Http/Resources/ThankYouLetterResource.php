<?php

declare(strict_types=1);

namespace Modules\Letters\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Identity\Models\User;
use Modules\Letters\Models\ThankYouLetter;
use Modules\Letters\Policies\LetterAccess;

/**
 * A thank-you letter. The employee's manager only learns that one was issued (#7): id, subject, issued date.
 *
 * @mixin ThankYouLetter
 */
final class ThankYouLetterResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $user = $request->user();
        $full = $user instanceof User && app(LetterAccess::class)->thankYouFull($user, $this->resource);

        $summary = [
            'id' => $this->id,
            'employee_id' => $this->employee_id,
            'employee_name' => $this->employee->full_name_ar,
            'subject' => $this->subject,
            'issued_at' => $this->issued_at?->toIso8601String(),
            /** false: title + date only (the employee's manager). */
            'is_full_view' => $full,
        ];

        if (! $full) {
            return $summary;
        }

        return [
            ...$summary,
            /** TL-YYYY-NNNN, null until issued. */
            'number' => $this->number,
            /** draft | issued | cancelled */
            'status' => $this->status->value,
            /** Safe HTML (escaped text with line breaks). */
            'body' => $this->body,
            'template_id' => $this->template_id,
            'drafted_by_user_id' => $this->drafted_by_user_id,
            'approved_by_user_id' => $this->approved_by_user_id,
            'acknowledged_at' => $this->acknowledged_at?->toIso8601String(),
            'employee_document_id' => $this->employee_document_id,
            /** @var list<string> Ids of the uploaded signed copies (download via attachments/{id}/download). */
            'signed_copy_attachment_ids' => $this->attachments->where('purpose', 'signed_copy')->pluck('id')->values()->all(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
