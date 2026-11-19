<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Modules\Attendance\Models\AttendanceImportBatch;

/** One import batch (404 when missing; resolved here so the permission check runs first). */
final class ShowImportBatch
{
    public function handle(string $id): AttendanceImportBatch
    {
        return AttendanceImportBatch::query()->whereKey($id)->firstOrFail();
    }
}
