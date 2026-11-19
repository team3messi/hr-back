<?php

declare(strict_types=1);

namespace Modules\Store\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Store\Models\StockMovement;
use Modules\Store\Models\StoreItem;

/** An item's stock ledger, newest first (store.view_all). */
final class ListItemMovements
{
    /** @return LengthAwarePaginator<int, StockMovement> */
    public function handle(StoreItem $item, int $perPage): LengthAwarePaginator
    {
        return $item->movements()->orderByDesc('occurred_at')->orderByDesc('id')->paginate($perPage);
    }
}
