<?php

declare(strict_types=1);

namespace Modules\Requests\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Identity\Models\User;
use Modules\Requests\Models\FaultReport;
use Modules\Requests\Models\RequestAttachment;
use Modules\Requests\Services\RequestAbilities;

/** @mixin FaultReport */
final class FaultReportResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            /** F3: true ⇔ POST fault-reports/{id}/status answers 2xx now (with an allowed next status). */
            'abilities' => RequestAbilities::forFaultReport($request->user() instanceof User ? $request->user() : null, $this->resource),
            'reporter' => $this->whenLoaded('reporter', fn (): array => [
                'id' => $this->reporter->id,
                'name' => $this->reporter->translatedName(),
            ]),
            /** The reporter's department at report time. */
            'department' => $this->whenLoaded('department', fn (): array => [
                'id' => $this->department->id,
                'name' => $this->department->name,
            ]),
            'item_text' => $this->item_text,
            /** The linked custody item (K10), or null. */
            'custody_record_id' => $this->custody_record_id,
            'location' => $this->location,
            'description' => $this->description,
            /** open | in_progress | resolved | closed_not_fault */
            'status' => $this->status,
            /**
             * Status label in the request language.
             *
             * @var string
             */
            'status_label' => __($this->status->labelKey()),
            /** Note of the latest status change. */
            'status_note' => $this->status_note,
            'handled_by' => $this->whenLoaded('handledBy', fn (): ?array => $this->handledBy === null ? null : [
                'id' => $this->handledBy->id,
                'name' => $this->handledBy->name,
            ]),
            /** ISO 8601; set when resolved or closed (not a fault). */
            'resolved_at' => $this->resolved_at?->toIso8601String(),
            /** ISO 8601 */
            'created_at' => $this->created_at?->toIso8601String(),
            /** The photo (metadata), or null. */
            'photo' => $this->whenLoaded('attachments', function (): ?AttachmentResource {
                $photo = $this->attachments->first();

                return $photo instanceof RequestAttachment ? new AttachmentResource($photo) : null;
            }),
            /** Status history, oldest first (detail view only). */
            'history' => $this->whenLoaded('statusChanges', fn (): array => self::history($this->resource)),
        ];
    }

    /**
     * The status changes, oldest first (a typed method, so the OpenAPI document gets the item shape).
     *
     * @return list<array{from_status: string|null, to_status: string, note: string|null, changed_by: array{id: string, name: string}|null, occurred_at: string}>
     */
    private static function history(FaultReport $report): array
    {
        $rows = [];

        foreach ($report->statusChanges as $change) {
            $rows[] = [
                /** @var 'open'|'in_progress'|'resolved'|'closed_not_fault'|null */
                'from_status' => $change->from_status?->value,
                /** @var 'open'|'in_progress'|'resolved'|'closed_not_fault' */
                'to_status' => $change->to_status->value,
                /** @var string|null */
                'note' => $change->note,
                /** @var array{id: string, name: string}|null */
                'changed_by' => $change->changedBy === null ? null : ['id' => $change->changedBy->id, 'name' => $change->changedBy->name],
                /** ISO 8601 */
                'occurred_at' => $change->occurred_at->toIso8601String(),
            ];
        }

        return $rows;
    }
}
