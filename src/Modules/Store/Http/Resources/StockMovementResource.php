<?php

declare(strict_types=1);

namespace Modules\Store\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Shared\Http\Resources\LoadsSummaries;
use Modules\Shared\Support\Summaries;
use Modules\Store\Models\StockMovement;
use Modules\Store\Services\Decimal;

/** @mixin StockMovement */
final class StockMovementResource extends JsonResource
{
    use LoadsSummaries;

    /** @return list<string> */
    protected static function summaryRelations(): array
    {
        return ['item', 'actor.employee'];
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $this->loadSummaries();

        return [
            'id' => $this->id,
            'item_id' => $this->item_id,
            /** Summary (display fields only; null when you may not open it). */
            'item' => Summaries::item($this->resource->item),
            /** receipt | handover | return | adjustment_in | adjustment_out | write_off */
            'type' => $this->type,
            'direction' => $this->direction,
            'quantity' => Decimal::display($this->quantity),
            'balance_after' => Decimal::display($this->balance_after),
            'occurred_at' => $this->occurred_at->toIso8601String(),
            'actor_user_id' => $this->actor_user_id,
            /** Summary (display fields only; null when you may not open it). */
            'actor' => Summaries::user($this->resource->actor, self::viewerOf($request)),
            'item_request_id' => $this->item_request_id,
            'handover_id' => $this->handover_id,
            'custody_record_id' => $this->custody_record_id,
            'unit_id' => $this->unit_id,
            'reason' => $this->reason,
            'supplier' => $this->supplier,
            'reference_no' => $this->reference_no,
        ];
    }
}
