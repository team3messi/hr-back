<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The request timeline is append-only like audit_logs: block TRUNCATE too (UPDATE/DELETE already blocked). */
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER approval_events_no_truncate
                BEFORE TRUNCATE ON approval_events
                FOR EACH STATEMENT EXECUTE FUNCTION hr_block_changes();
            CREATE TRIGGER leave_balance_entries_no_truncate
                BEFORE TRUNCATE ON leave_balance_entries
                FOR EACH STATEMENT EXECUTE FUNCTION hr_block_changes();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS approval_events_no_truncate ON approval_events;
            DROP TRIGGER IF EXISTS leave_balance_entries_no_truncate ON leave_balance_entries;
        SQL);
    }
};
