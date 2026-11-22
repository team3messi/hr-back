<?php

declare(strict_types=1);

namespace Modules\Clearance\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Modules\Clearance\Enums\ClearanceStatus;
use Modules\Clearance\Models\Clearance;
use Modules\Clearance\Services\ClearanceAccess;
use Modules\Identity\Models\User;

/** The clearances the viewer may act on, newest first, optionally by status. */
final readonly class ListClearances
{
    public function __construct(private ClearanceAccess $access) {}

    /** @return LengthAwarePaginator<int, Clearance> */
    public function handle(User $user, ?ClearanceStatus $status, int $perPage): LengthAwarePaginator
    {
        return $this->access->scope(Clearance::query(), $user)
            ->with(['employee', 'items', 'certificates'])
            ->when($status !== null, fn (Builder $q) => $q->where('status', $status))
            ->orderByDesc('opened_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }
}
