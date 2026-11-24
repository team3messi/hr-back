<?php

declare(strict_types=1);

namespace Modules\Store\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Identity\Models\User;
use Modules\Store\Models\Handover;
use Modules\Store\Models\ItemRequest;
use Modules\Store\Models\ItemRequestLine;
use Modules\Store\Services\Decimal;
use Modules\Store\Services\ItemRequestAbilities;
use Modules\Workflow\Http\Resources\ApprovalInstanceResource;
use Modules\Workflow\Models\ApprovalInstance;

/** @mixin ItemRequest */
final class ItemRequestResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $itemRequest = $this->resource;

        return [
            'id' => $itemRequest->id,
            /** G-36: the request number, IR-YYYY-NNNN (sequential per year). */
            'number' => $itemRequest->number,
            /** F3: what you may do on this request now (true ⇔ the action route answers 2xx). */
            'abilities' => ItemRequestAbilities::for($request->user() instanceof User ? $request->user() : null, $itemRequest),
            'employee' => $this->whenLoaded('employee', fn (): array => [
                'id' => $itemRequest->employee->id,
                'employee_number' => $itemRequest->employee->employee_number,
                'name' => $itemRequest->employee->translatedName(),
            ]),
            /** Shared (department) custody request when set (K1). */
            'for_department' => $this->whenLoaded('forDepartment', fn (): ?array => $itemRequest->forDepartment === null ? null : [
                'id' => $itemRequest->forDepartment->id,
                'name' => $itemRequest->forDepartment->name,
            ]),
            'reason' => $itemRequest->reason,
            /** pending | approved | rejected | cancelled | partially_handed_over | handed_over | closed */
            'status' => $itemRequest->status,
            /**
             * `status` as text in the request's language (V28); a label, not a code.
             *
             * @var string
             */
            'status_label' => __('store.request_statuses.'.$itemRequest->status->value),
            'awaiting' => $this->whenLoaded('approvalInstance', fn (): ?string => $itemRequest->approvalInstance instanceof ApprovalInstance
                ? $itemRequest->approvalInstance->currentStep()?->translatedLabel()
                : null),
            'close_note' => $itemRequest->close_note,
            'submitted_by_user_id' => $itemRequest->submitted_by_user_id,
            'lines' => $this->whenLoaded('lines', fn (): array => $itemRequest->lines->map(fn (ItemRequestLine $line): array => [
                'id' => $line->id,
                'item' => ['id' => $line->item->id, 'name' => $line->item->name, 'unit' => $line->item->unit, 'kind' => $line->item->kind, 'track_serials' => $line->item->track_serials],
                'quantity_requested' => Decimal::display($line->quantity_requested),
                /** Lowered by HR (K5); null until approved. */
                'quantity_approved' => $line->quantity_approved === null ? null : Decimal::display($line->quantity_approved),
                'quantity_handed_over' => Decimal::display($line->quantity_handed_over),
                'quantity_remaining' => Decimal::display($line->remaining()),
                'approval_note' => $line->approval_note,
            ])->values()->all()),
            'handovers' => $this->whenLoaded('handovers', fn (): array => $itemRequest->handovers->map(fn (Handover $h): array => [
                'id' => $h->id, 'number' => $h->number, 'handed_over_at' => $h->handed_over_at->toIso8601String(), 'acknowledged_at' => $h->acknowledged_at?->toIso8601String(),
            ])->values()->all()),
            'approval' => $this->when(
                $itemRequest->relationLoaded('approvalInstance') && $itemRequest->approvalInstance?->relationLoaded('events') === true,
                fn () => $itemRequest->approvalInstance === null ? null : new ApprovalInstanceResource($itemRequest->approvalInstance),
            ),
            'created_at' => $itemRequest->created_at?->toIso8601String(),
        ];
    }
}
