<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Modules\Custody\Models\Room;
use Modules\Custody\Services\RoomAccess;
use Modules\Identity\Models\User;

/** R11: the rooms the viewer may open (scoped first), then the filters; by department, then name. */
final readonly class ListRooms
{
    public function __construct(private RoomAccess $access) {}

    /**
     * @param  array{department_id: ?string, general: ?bool, is_active: ?bool, search: ?string}  $filters
     * @return LengthAwarePaginator<int, Room>
     */
    public function handle(User $viewer, array $filters, int $perPage): LengthAwarePaginator
    {
        $query = $this->access->scope(Room::query(), $viewer);

        if ($filters['department_id'] !== null) {
            $query->where('department_id', $filters['department_id']);
        }

        if ($filters['general'] !== null) {
            $query->where('general', $filters['general']);
        }

        if ($filters['is_active'] !== null) {
            $query->where('is_active', $filters['is_active']);
        }

        if ($filters['search'] !== null && $filters['search'] !== '') {
            $like = '%'.addcslashes($filters['search'], '\\%_').'%';
            $query->where(fn (Builder $q) => $q->where('name_ar', 'ilike', $like)->orWhere('name_en', 'ilike', $like)->orWhere('code', 'ilike', $like));
        }

        return $query->with('department')->withCount('members')
            ->orderBy('department_id')->orderBy('name_ar')->orderBy('id')
            ->paginate($perPage);
    }
}
