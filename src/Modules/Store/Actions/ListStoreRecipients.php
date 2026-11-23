<?php

declare(strict_types=1);

namespace Modules\Store\Actions;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;

/**
 * V25: ACTIVE employees a storekeeper may hand items over or transfer custody to, by name (Arabic / English) or employee
 * number only (never email / phone), at most 50, never the caller's own record. Ordered by name.
 */
final readonly class ListStoreRecipients
{
    public const int LIMIT = 50;

    /** @return Collection<int, Employee> */
    public function handle(User $viewer, ?string $search): Collection
    {
        $like = $search === null || $search === '' ? null : '%'.addcslashes($search, '\\%_').'%';

        return Employee::query()
            ->where('status', EmployeeStatus::Active)
            ->when($viewer->employee_id !== null, fn (Builder $q) => $q->whereKeyNot($viewer->employee_id))
            ->when($like !== null, fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->where('full_name_ar', 'ilike', $like)
                ->orWhere('full_name_en', 'ilike', $like)
                ->orWhere('employee_number', 'ilike', $like)))
            ->with('department:id,name_ar,name_en')
            ->orderBy('full_name_ar')
            ->orderBy('id')
            ->limit(self::LIMIT)
            ->get(['id', 'employee_number', 'full_name_ar', 'full_name_en', 'department_id']);
    }
}
