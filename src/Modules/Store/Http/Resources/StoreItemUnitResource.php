<?php

declare(strict_types=1);

namespace Modules\Store\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Store\Models\StoreItemUnit;

/** @mixin StoreItemUnit */
final class StoreItemUnitResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'item_id' => $this->item_id,
            'serial_number' => $this->serial_number,
            /** in_stock | in_custody | written_off */
            'status' => $this->status,
            'notes' => $this->notes,
        ];
    }
}
