<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * E10: the carry-over job is re-runnable and posts correcting delta rows, so several carry_over rows per
     * (employee, type, year) must be allowed. Grants and openings stay one per year; concurrency is handled by
     * the per-employee leave lock.
     */
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            DROP INDEX IF EXISTS leave_balance_entries_one_yearly;
            CREATE UNIQUE INDEX leave_balance_entries_one_yearly
                ON leave_balance_entries (employee_id, leave_type_id, year, kind) WHERE kind IN ('grant', 'opening');
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP INDEX IF EXISTS leave_balance_entries_one_yearly;
            CREATE UNIQUE INDEX leave_balance_entries_one_yearly
                ON leave_balance_entries (employee_id, leave_type_id, year, kind) WHERE kind IN ('carry_over', 'grant', 'opening');
        SQL);
    }
};
