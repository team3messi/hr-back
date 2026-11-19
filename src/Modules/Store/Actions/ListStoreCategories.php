<?php

declare(strict_types=1);

namespace Modules\Store\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Store\Models\StoreCategory;

final class ListStoreCategories
{
    /** @return LengthAwarePaginator<int, StoreCategory> */
    public function handle(?bool $active, int $perPage): LengthAwarePaginator
    {
        return StoreCategory::query()
            ->when($active !== null, fn ($query) => $query->where('is_active', $active))
            ->orderBy('name_ar')
            ->paginate($perPage);
    }
}
