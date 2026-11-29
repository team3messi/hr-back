<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * V51: contracts of employees terminated before the rule still read as in force. Each one in force on the termination
 * date (open-ended or ending later) now ends on that date. Not reversible: the earlier end date is not known.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            UPDATE contracts AS c
            SET ends_on = e.terminated_at, updated_at = NOW()
            FROM employees AS e
            WHERE e.id = c.employee_id
              AND e.status = 'terminated'
              AND e.terminated_at IS NOT NULL
              AND c.deleted_at IS NULL
              AND c.starts_on <= e.terminated_at
              AND (c.ends_on IS NULL OR c.ends_on > e.terminated_at)
            SQL);
    }

    public function down(): void
    {
        // The earlier end dates are not kept: nothing to restore.
    }
};
