<?php

declare(strict_types=1);

namespace Modules\Circulars\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Circulars\Models\Circular;
use Modules\Circulars\Models\CircularRecipient;

/** A circular's recipients with their read / acknowledgment state (pending first). */
final class ListCircularRecipients
{
    /** @return LengthAwarePaginator<int, CircularRecipient> */
    public function handle(Circular $circular, ?bool $acknowledged, int $perPage): LengthAwarePaginator
    {
        return $circular->recipients()
            ->with('employee')
            ->when($acknowledged !== null, fn ($q) => $acknowledged ? $q->whereNotNull('acknowledged_at') : $q->whereNull('acknowledged_at'))
            ->orderByRaw('acknowledged_at IS NOT NULL')
            ->orderBy('id')
            ->paginate($perPage);
    }
}
