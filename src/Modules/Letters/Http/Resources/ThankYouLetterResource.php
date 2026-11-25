<?php

declare(strict_types=1);

namespace Modules\Letters\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Identity\Models\User;
use Modules\Letters\Models\ThankYouLetter;
use Modules\Letters\Policies\LetterAccess;
use Modules\Letters\Services\LetterAbilities;
use Modules\Shared\Http\Resources\LoadsSummaries;
use Modules\Shared\Support\Summaries;

/**
 * A thank-you letter. The employee's manager only learns that one was issued (#7): id, subject, issued date.
 *
 * @mixin ThankYouLetter
 */
final class ThankYouLetterResource extends JsonResource
{
    use LoadsSummaries;

    /** @return list<string> */
    protected static function summaryRelations(): array
    {
        return ['employee', 'draftedBy.employee', 'approvedBy.employee'];
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $this->loadSummaries();

        $user = $request->user();
        $full = $user instanceof User && app(LetterAccess::class)->thankYouFull($user, $this->resource);

        $head = [
            'id' => $this->id,
            /**
             * F3: what the viewer may do on this letter now (same rules as the endpoints).
             *
             * @var array{update: bool, cancel: bool, approve: bool, acknowledge: bool, signed_copy: bool, view_pdf_link: bool}
             */
            'abilities' => $user instanceof User
                ? app(LetterAbilities::class)->thankYou($user, $this->resource)
                : array_fill_keys(['update', 'cancel', 'approve', 'acknowledge', 'signed_copy', 'view_pdf_link'], false),
        ];
        $summary = [
            'employee_id' => $this->employee_id,
            'employee_name' => $this->employee->translatedName(), // in the request language
            'subject' => $this->subject,
            'issued_at' => $this->issued_at?->toIso8601String(),
            /** false: title + date only (the employee's manager). */
            'is_full_view' => $full,
        ];

        // `view` (the OpenAPI discriminator): summary (the employee's manager: title + date) | full.
        if (! $full) {
            return [...$head, 'view' => 'summary', ...$summary];
        }

        return [
            ...$head,
            'view' => 'full',
            ...$summary,
            /** Summary (full view only; display fields). */
            'employee' => Summaries::employee($this->resource->employee, self::viewerOf($request), visible: true),
            /** TL-YYYY-NNNN, null until issued. */
            'number' => $this->number,
            /** draft | issued | cancelled */
            'status' => $this->status->value,
            /** Safe HTML (escaped text with line breaks). */
            'body' => $this->body,
            'template_id' => $this->template_id,
            'drafted_by_user_id' => $this->drafted_by_user_id,
            /** Summary (display fields only; null when you may not open it). */
            'drafted_by' => Summaries::user($this->resource->draftedBy, self::viewerOf($request)),
            'approved_by_user_id' => $this->approved_by_user_id,
            /** Summary (display fields only; null when you may not open it). */
            'approved_by' => Summaries::user($this->resource->approvedBy, self::viewerOf($request)),
            'acknowledged_at' => $this->acknowledged_at?->toIso8601String(),
            'employee_document_id' => $this->employee_document_id,
            /** @var list<string> Ids of the uploaded signed copies (download via attachments/{id}/download). */
            'signed_copy_attachment_ids' => $this->attachments->where('purpose', 'signed_copy')->pluck('id')->values()->all(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
