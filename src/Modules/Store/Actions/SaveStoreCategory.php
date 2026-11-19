<?php

declare(strict_types=1);

namespace Modules\Store\Actions;

use Modules\Store\Models\StoreCategory;

final class SaveStoreCategory
{
    /** @param  array<string, mixed>  $attributes */
    public function handle(?StoreCategory $category, array $attributes): StoreCategory
    {
        $category ??= new StoreCategory(['is_active' => true]);
        $category->fill($attributes)->save();

        return $category;
    }
}
