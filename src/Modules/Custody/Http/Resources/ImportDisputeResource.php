<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Custody\Models\CustodyImportDispute;
use Modules\Custody\Services\ImportDisputeAccess;
use Modules\Identity\Models\User;

/** @mixin CustodyImportDispute */
final class ImportDisputeResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $mayDecide = $viewer instanceof User && $this->isPending() && app(ImportDisputeAccess::class)->mayDecide($viewer, $this->resource);

        return [
            'id' => $this->id,
            /** true ⇔ POST custody/import-disputes/{id}/reject | uphold answers 2xx now (with a valid body). */
            'abilities' => [
                'reject' => $mayDecide,
                'uphold' => $mayDecide,
            ],
            'store_import_id' => $this->store_import_id,
            /** pending | rejected | upheld */
            'status' => $this->status,
            'reason' => $this->reason,
            /** employee (personal custody) | department (department custody) */
            'holder_type' => $this->employee_id !== null ? 'employee' : 'department',
            'holder_employee' => $this->whenLoaded('employee', fn (): ?array => $this->employee === null ? null : [
                'id' => $this->employee->id,
                'employee_number' => $this->employee->employee_number,
                'name' => $this->employee->translatedName(),
            ]),
            'holder_department' => $this->whenLoaded('department', fn (): ?array => $this->department === null ? null : [
                'id' => $this->department->id,
                'name' => $this->department->name,
            ]),
            'submitted_by' => $this->whenLoaded('submittedBy', fn (): array => [
                'id' => $this->submittedBy->id,
                'name' => $this->submittedBy->employee?->translatedName() ?? $this->submittedBy->name,
            ]),
            'decided_by' => $this->whenLoaded('decidedBy', fn (): ?array => $this->decidedBy === null ? null : [
                'id' => $this->decidedBy->id,
                'name' => $this->decidedBy->employee?->translatedName() ?? $this->decidedBy->name,
            ]),
            'decided_at' => $this->decided_at?->toIso8601String(),
            'decision_note' => $this->decision_note,
            'created_at' => $this->created_at?->toIso8601String(),
            /** The disputed custody; `action` (close | transfer) is set on the lines an upheld decision applied to. */
            'lines' => $this->whenLoaded('lines', fn (): array => $this->lineRows()),
        ];
    }

    /**
     * @return list<array{id: string, custody_record_id: string, action: string|null, item: array{id: string, code: string|null, name: string}, quantity: string, custody_status: string}>
     */
    private function lineRows(): array
    {
        $rows = [];

        foreach ($this->lines as $line) {
            $rows[] = [
                'id' => $line->id,
                'custody_record_id' => $line->custody_record_id,
                /** close | transfer | null */
                'action' => $line->action?->value,
                'item' => ['id' => $line->record->item->id, 'code' => $line->record->item->code, 'name' => $line->record->item->name],
                /** Decimal string. */
                'quantity' => $line->record->quantity,
                /** The custody's current status: open | returned | written_off | transferred */
                'custody_status' => $line->record->status->value,
            ];
        }

        return $rows;
    }
}
