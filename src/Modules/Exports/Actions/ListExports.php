<?php

declare(strict_types=1);

namespace Modules\Exports\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Exports\Models\Export;
use Modules\Identity\Models\User;

/** The requester's own exports only, newest first. */
final readonly class ListExports
{
    /** @return LengthAwarePaginator<int, Export> */
    public function handle(User $user, int $perPage): LengthAwarePaginator
    {
        return Export::query()->where('user_id', $user->id)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($perPage);
    }
}
