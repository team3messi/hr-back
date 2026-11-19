<?php

declare(strict_types=1);

namespace Modules\Leave\Services;

use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Serializes every write on one employee's leave (adjustments, openings, jobs, requests): a
 * transaction-level Postgres advisory lock on "leave:{employee_id}", released at commit/rollback.
 */
final class LeaveLock
{
    /** Must be called inside a database transaction. */
    public function forEmployee(string $employeeId): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('LeaveLock::forEmployee() must run inside a database transaction.');
        }

        DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['leave:'.$employeeId]);
    }
}
