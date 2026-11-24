<?php

declare(strict_types=1);

namespace Modules\Store\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;
use Modules\Identity\Models\User;
use Modules\Requests\Http\Resources\AttachmentResource;
use Modules\Shared\Http\Resources\LoadsSummaries;
use Modules\Shared\Support\Summaries;
use Modules\Store\Enums\StoreItemKind;
use Modules\Store\Enums\StoreUnit;
use Modules\Store\Models\Handover;
use Modules\Store\Services\Decimal;

/** @mixin Handover */
final class HandoverResource extends JsonResource
{
    use LoadsSummaries;

    /** @return list<string> */
    protected static function summaryRelations(): array
    {
        return ['handedOverBy.employee'];
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $this->loadSummaries();

        $handover = $this->resource;

        $viewer = $request->user();
        $gate = $viewer instanceof User ? Gate::forUser($viewer) : null;

        return [
            'id' => $handover->id,
            /** F3: true ⇔ POST handovers/{id}/acknowledge | attachments answers 2xx now. */
            'abilities' => [
                // HandoverService::acknowledge: the receiver, once (a second acknowledgment is refused).
                'acknowledge' => $gate !== null && $handover->acknowledged_at === null && $gate->allows('acknowledge', $handover),
                'attachments' => $gate !== null && $gate->allows('attach', $handover),
                // A3: GET handovers/{id}/print-link (same visibility as the record).
                'view_print_link' => $gate !== null && $gate->allows('view', $handover),
            ],
            /** HO-YYYY-NNNN */
            'number' => $handover->number,
            'item_request_id' => $handover->item_request_id,
            /** employee | department */
            'recipient_type' => $handover->recipient_type,
            'recipient_employee' => $this->whenLoaded('recipientEmployee', fn (): ?array => $handover->recipientEmployee === null ? null : [
                'id' => $handover->recipientEmployee->id, 'name' => $handover->recipientEmployee->translatedName(),
            ]),
            'recipient_department' => $this->whenLoaded('recipientDepartment', fn (): ?array => $handover->recipientDepartment === null ? null : [
                'id' => $handover->recipientDepartment->id, 'name' => $handover->recipientDepartment->name,
            ]),
            'received_by' => $this->whenLoaded('receivedBy', fn (): array => ['id' => $handover->receivedBy->id, 'name' => $handover->receivedBy->translatedName()]),
            'handed_over_by_user_id' => $handover->handed_over_by_user_id,
            /** Summary (display fields only; null when you may not open it). */
            'handed_over_by' => Summaries::user($this->resource->handedOverBy, self::viewerOf($request)),
            'handed_over_at' => $handover->handed_over_at->toIso8601String(),
            /** Required for a direct handover (no request); "transfer" for K8 transfers. */
            'reason' => $handover->reason,
            'notes' => $handover->notes,
            /** K2: set when the receiving employee confirmed receipt in the app. */
            'acknowledged_at' => $handover->acknowledged_at?->toIso8601String(),
            'transferred_from_custody_id' => $handover->transferred_from_custody_id,
            'lines' => $this->whenLoaded('lines', fn () => self::lines($handover)),
            /** Scan of the paper-signed record (optional). */
            'attachments' => AttachmentResource::collection($this->whenLoaded('attachments')),
        ];
    }

    /**
     * The handed-over lines (a typed method, so the OpenAPI document gets the item shape).
     *
     * @return list<array{id: string, item: array{id: string, name: string, unit: StoreUnit, kind: StoreItemKind}, unit: array{id: string, serial_number: string}|null, quantity: string}>
     */
    private static function lines(Handover $handover): array
    {
        $rows = [];

        foreach ($handover->lines as $line) {
            $rows[] = [
                'id' => $line->id,
                'item' => ['id' => $line->item->id, 'name' => $line->item->name, 'unit' => $line->item->unit, 'kind' => $line->item->kind],
                'unit' => $line->unit === null ? null : ['id' => $line->unit->id, 'serial_number' => $line->unit->serial_number],
                'quantity' => Decimal::display($line->quantity),
            ];
        }

        return $rows;
    }
}
