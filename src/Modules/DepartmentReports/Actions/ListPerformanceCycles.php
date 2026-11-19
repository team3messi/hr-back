<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Performance\Models\PerformanceCycle;

/** Cycles, newest first (performance.monitor). */
final class ListPerformanceCycles
{
    /** @return LengthAwarePaginator<int, PerformanceCycle> */
    public function handle(int $perPage): LengthAwarePaginator
    {
        return PerformanceCycle::query()->orderByDesc('year')->orderByDesc('month')->paginate($perPage);
    }
}
