<?php

declare(strict_types=1);

namespace Modules\Store\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Store\Models\StoreItem;

/** Catalog items by name; the below-minimum filter is for store.view_all only (others never see quantities, K4). */
final class ListStoreItems
{
    /** @return LengthAwarePaginator<int, StoreItem> */
    public function handle(User $viewer, ?string $categoryId, ?string $kind, ?bool $active, ?string $search, bool $belowMin, int $perPage): LengthAwarePaginator
    {
        return StoreItem::query()
            ->withDelivered()
            ->with('category')
            ->when($categoryId !== null, fn (Builder $q) => $q->where('category_id', $categoryId))
            ->when($kind !== null, fn (Builder $q) => $q->where('kind', $kind))
            ->when($active !== null, fn (Builder $q) => $q->where('is_active', $active))
            ->when($search !== null, function (Builder $q) use ($search): void {
                $like = '%'.addcslashes($search ?? '', '%_\\').'%';
                $q->where(fn (Builder $w) => $w->where('name_ar', 'ilike', $like)->orWhere('name_en', 'ilike', $like)->orWhere('code', 'ilike', $like));
            })
            ->when($belowMin && $viewer->can(Permission::StoreViewAll->value), fn (Builder $q) => $q->whereColumn('current_stock', '<', 'min_stock'))
            ->orderBy('name_ar')
            ->paginate($perPage);
    }
}
