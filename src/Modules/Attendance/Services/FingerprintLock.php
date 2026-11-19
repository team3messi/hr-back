<?php

declare(strict_types=1);

namespace Modules\Attendance\Services;

use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Serializes everything that matches punches to employees for the same fingerprint ID (recording punches, linking
 * unmatched punches, setting an employee's fingerprint ID), so a punch can never be stored unmatched while a link for
 * its ID is committing. Transaction-scoped PostgreSQL advisory locks; IDs are locked in sorted order (no deadlocks).
 */
final class FingerprintLock
{
    /** @param  list<string>  $normalizedIds  already normalized with FingerprintId::normalize() */
    public static function acquire(array $normalizedIds): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('FingerprintLock::acquire() must run inside a database transaction.');
        }

        $ids = array_values(array_unique($normalizedIds));
        sort($ids, SORT_STRING);

        if ($ids === []) {
            return;
        }

        // One round trip: the keys are locked in sorted order by the ordered subquery.
        $keys = '{'.implode(',', array_map(fn (string $id): string => '"fingerprint:'.addcslashes($id, '"\\').'"', $ids)).'}';

        DB::select(
            'SELECT pg_advisory_xact_lock(hashtextextended(k, 0)) FROM (SELECT unnest(?::text[]) AS k ORDER BY 1) AS keys',
            [$keys],
        );
    }
}
