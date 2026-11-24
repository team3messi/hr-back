<?php

declare(strict_types=1);

namespace Modules\Employees\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Employees\Models\Contract;
use Modules\Employees\Models\Employee;

final class ListContracts
{
    /** @return LengthAwarePaginator<int, Contract> newest first, deleted contracts excluded */
    public function handle(Employee $employee, int $perPage): LengthAwarePaginator
    {
        return $employee->contracts()->with(Contract::SUMMARY)->paginate($perPage);
    }
}
