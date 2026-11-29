<?php

declare(strict_types=1);

namespace Modules\Employees\Services;

use Illuminate\Support\Facades\DB;

/**
 * The next employee number, `emp-0001`, `emp-0002`, … (the number after the highest `emp-N` ever used, deleted
 * employees included; numbers of another shape, e.g. imported ones, are ignored). Call it inside the transaction
 * that saves the employee: a transaction-level advisory lock makes two concurrent hires take different numbers.
 */
final class EmployeeNumbers
{
    public const string PREFIX = 'emp-';

    private const int LOCK_KEY = 7_203_001;

    public function next(): string
    {
        DB::select('select pg_advisory_xact_lock(?)', [self::LOCK_KEY]);

        $highest = DB::table('employees')
            ->whereRaw("employee_number ~ '^emp-[0-9]+$'")
            ->max(DB::raw('cast(substr(employee_number, 5) as bigint)'));

        return sprintf('%s%04d', self::PREFIX, ((int) $highest) + 1);
    }
}
