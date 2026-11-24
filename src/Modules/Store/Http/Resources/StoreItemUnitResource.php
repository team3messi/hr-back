<?php

declare(strict_types=1);

namespace Modules\Store\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Shared\Http\Resources\LoadsSummaries;
use Modules\Shared\Support\Summaries;
use Modules\Store\Models\StoreItemUnit;

/** @mixin StoreItemUnit */
final class StoreItemUnitResource extends JsonResource
{
    use LoadsSummaries;

    /** @return list<string> */
    protected static function summaryRelations(): array
    {
        return ['item'];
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
            'serial_number' => $this->serial_number,
            /** in_stock | in_custody | written_off */
            'status' => $this->status,
            'notes' => $this->notes,
        ];
    }
}
