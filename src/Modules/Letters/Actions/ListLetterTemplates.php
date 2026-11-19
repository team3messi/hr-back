<?php

declare(strict_types=1);

namespace Modules\Letters\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Letters\Enums\LetterKind;
use Modules\Letters\Models\LetterTemplate;

/** Letter templates, by kind then newest first. */
final class ListLetterTemplates
{
    /** @return LengthAwarePaginator<int, LetterTemplate> */
    public function handle(?LetterKind $kind, ?bool $active, int $perPage): LengthAwarePaginator
    {
        return LetterTemplate::query()
            ->when($kind !== null, fn ($q) => $q->where('kind', $kind))
            ->when($active !== null, fn ($q) => $q->where('is_active', $active))
            ->orderBy('kind')
            ->orderByDesc('is_active')
            ->orderByDesc('updated_at')
            ->paginate($perPage);
    }
}
