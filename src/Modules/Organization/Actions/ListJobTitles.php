<?php

declare(strict_types=1);

namespace Modules\Organization\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Organization\Models\JobTitle;

final class ListJobTitles
{
    /** @return LengthAwarePaginator<int, JobTitle> */
    public function handle(?bool $active, int $perPage): LengthAwarePaginator
    {
        return JobTitle::query()
            ->when($active !== null, fn ($query) => $query->where('is_active', $active))
            ->orderBy('name_ar')
            ->paginate($perPage);
    }
}
