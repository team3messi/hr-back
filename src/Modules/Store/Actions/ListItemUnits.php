<?php

declare(strict_types=1);

namespace Modules\Store\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Store\Models\StoreItem;
use Modules\Store\Models\StoreItemUnit;

/** An item's serial units, optionally by status (store.view_all). */
final class ListItemUnits
{
    /** @return LengthAwarePaginator<int, StoreItemUnit> */
    public function handle(StoreItem $item, ?string $status, int $perPage): LengthAwarePaginator
    {
        return $item->units()
            ->when($status !== null, fn ($query) => $query->where('status', $status))
            ->orderBy('serial_number')
            ->paginate($perPage);
    }
}
