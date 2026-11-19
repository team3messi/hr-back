<?php

declare(strict_types=1);

namespace Modules\Documents\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Documents\Models\DocumentType;

final class ListDocumentTypes
{
    /** @return LengthAwarePaginator<int, DocumentType> */
    public function handle(?bool $isActive, int $perPage): LengthAwarePaginator
    {
        $query = DocumentType::query();

        if ($isActive !== null) {
            $query->where('is_active', $isActive);
        }

        return $query->orderBy('name_ar')->paginate($perPage);
    }
}
