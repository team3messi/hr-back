<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Attendance\Models\AttendanceImportBatch;

/** Import batches, newest first. */
final class ListImportBatches
{
    /** @return LengthAwarePaginator<int, AttendanceImportBatch> */
    public function handle(int $perPage): LengthAwarePaginator
    {
        return AttendanceImportBatch::query()->latest()->orderByDesc('id')->paginate($perPage);
    }
}
