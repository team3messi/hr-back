<?php

declare(strict_types=1);

namespace Modules\Identity\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Modules\Identity\Models\User;

/** Paginated account list with search (name, email, employee number) and role / active filters. */
final class ListUsers
{
    /** @return LengthAwarePaginator<int, User> */
    public function handle(?string $search, ?string $role, ?bool $isActive, int $perPage): LengthAwarePaginator
    {
        return User::query()
            ->with(['roles', 'employee'])
            ->when($search !== null && $search !== '', function (Builder $query) use ($search): void {
                $like = '%'.addcslashes((string) $search, '%_\\').'%';

                $query->where(fn (Builder $q) => $q
                    ->where('name', 'ilike', $like)
                    ->orWhere('email', 'ilike', $like)
                    ->orWhereHas('employee', fn (Builder $e) => $e->where('employee_number', 'ilike', $like)));
            })
            ->when($role, fn (Builder $query, string $role) => $query->role($role))
            ->when($isActive !== null, fn (Builder $query) => $query->where('is_active', $isActive))
            ->orderBy('name')
            ->orderBy('id')
            ->paginate($perPage);
    }
}
