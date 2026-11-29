<?php

declare(strict_types=1);

namespace Modules\Clearance\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Clearance\Enums\ClearanceItemKind;
use Modules\Clearance\Enums\ClearanceItemStatus;
use Modules\Clearance\Enums\ClearanceStatus;
use Modules\Clearance\Models\Clearance;
use Modules\Clearance\Models\ClearanceCertificate;
use Modules\Clearance\Models\ClearanceItem;
use Modules\Clearance\Services\ClearanceAccess;
use Modules\Custody\Models\CustodyRecord;
use Modules\Custody\Services\CustodyRecords;
use Modules\Identity\Models\User;
use Modules\Store\Services\Decimal;

/**
 * A clearance with its checklist and certificates (HR only). Items name their subject by id only (the custody record,
 * the cancelled request, …); never a complaint.
 *
 * @mixin Clearance
 */
final class ClearanceResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $user = $request->user();
        $mayAct = $user instanceof User && app(ClearanceAccess::class)->mayAct($user, $this->resource);
        $items = $this->items;
        $custody = $this->custodyDetails(array_values($items->all()));
        $pending = $items->contains(fn (ClearanceItem $i): bool => $i->status === ClearanceItemStatus::Pending);

        return [
            'id' => $this->id,
            /**
             * F3: what the viewer may do now (same rules as the endpoints).
             *
             * @var array{add_item: bool, issue_certificate: bool, reissue_certificate: bool}
             */
            'abilities' => [
                'add_item' => $mayAct,
                'issue_certificate' => $mayAct && ! $pending && $this->status !== ClearanceStatus::Complete,
                /** A complete clearance can get its certificate again, in the current print layout. */
                'reissue_certificate' => $mayAct && ! $pending && $this->status === ClearanceStatus::Complete && $this->certificates->isNotEmpty(),
            ],
            'employee_id' => $this->employee_id,
            'employee_name' => $this->employee->translatedName(), // in the request language
            'employee_number' => $this->employee->employee_number,
            'terminated_at' => $this->terminated_at->toDateString(),
            /** open | complete | reopened (a new item after a certificate, Q-CL3) */
            'status' => $this->status->value,
            'opened_at' => $this->opened_at->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            /** @var list<array{id: string, kind: 'custody_record'|'item_request'|'leave_request'|'administrative_need'|'fingerprint_correction'|'memo'|'schedule_override'|'delegation'|'evaluation_as_evaluator'|'manual', title: string|null, subject_id: string|null, status: 'pending'|'done'|'written_off'|'not_applicable', note: string|null, resolved_at: string|null, abilities: array{resolve: bool}}> */
            'items' => $items->map(fn (ClearanceItem $i): array => [
                'id' => $i->id,
                /** custody_record | item_request | leave_request | administrative_need | fingerprint_correction | memo | schedule_override | delegation | evaluation_as_evaluator | manual */
                'kind' => $i->kind->value,
                'title' => $i->title,
                'subject_id' => $i->subject_id,
                /** pending | done | written_off | not_applicable */
                'status' => $i->status->value,
                'note' => $i->note,
                /**
                 * custody_record items: what the employee holds (item, serial, quantity and how much is still to be received).
                 *
                 * @var array{item_name: string, serial_number: string|null, quantity: string, open_quantity: string}|null
                 */
                'custody' => $custody[$i->subject_id] ?? null,
                'resolved_at' => $i->resolved_at?->toIso8601String(),
                'abilities' => ['resolve' => $mayAct && $i->status === ClearanceItemStatus::Pending && ! $i->kind->closedByOwnFlow()],
            ])->values()->all(),
            /** @var list<array{id: string, document_id: string, issued_at: string, supersedes_id: string|null}> The PDF is the employee document `document_id`. */
            'certificates' => $this->certificates->map(fn (ClearanceCertificate $c): array => [
                'id' => $c->id,
                'document_id' => $c->document_id,
                'issued_at' => $c->issued_at->toIso8601String(),
                'supersedes_id' => $c->supersedes_id,
            ])->values()->all(),
        ];
    }

    /**
     * The custody behind each custody_record item, with what is still to be received back (one query for the page).
     *
     * @param  list<ClearanceItem>  $items
     * @return array<string, array{item_name: string, serial_number: string|null, quantity: string, open_quantity: string}>
     */
    private function custodyDetails(array $items): array
    {
        $ids = [];

        foreach ($items as $item) {
            if ($item->kind === ClearanceItemKind::CustodyRecord && $item->subject_id !== null) {
                $ids[] = $item->subject_id;
            }
        }

        if ($ids === []) {
            return [];
        }

        $rows = [];
        $records = CustodyRecord::query()->with(['item', 'unit'])
            ->withSum('returns', 'quantity')
            ->withSum(['writeOffs' => fn ($q) => $q->whereNull('custody_return_id')], 'quantity')
            ->whereKey($ids)->get();

        foreach ($records as $record) {
            $rows[$record->id] = [
                'item_name' => $record->item->name,
                'serial_number' => $record->unit?->serial_number,
                'quantity' => Decimal::display(CustodyRecords::decimal($record->quantity)),
                'open_quantity' => Decimal::display(Decimal::sub(
                    Decimal::sub(CustodyRecords::decimal($record->quantity), CustodyRecords::decimal($record->getAttribute('returns_sum_quantity'))),
                    CustodyRecords::decimal($record->getAttribute('write_offs_sum_quantity')),
                )),
            ];
        }

        return $rows;
    }
}
