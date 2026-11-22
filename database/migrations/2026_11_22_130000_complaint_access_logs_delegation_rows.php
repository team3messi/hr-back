<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 10, G-19 (owner, 2026-11-22): granting and revoking a CEO complaint delegation is logged in the complaint access
 * log (never audit_logs). Those rows belong to no complaint, so complaint_id becomes nullable for exactly these two
 * actions; every other access-log row still needs its complaint.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE complaint_access_logs ALTER COLUMN complaint_id DROP NOT NULL');
        DB::statement("ALTER TABLE complaint_access_logs ADD CONSTRAINT complaint_access_logs_complaint_required
            CHECK (complaint_id IS NOT NULL OR action IN ('delegation_granted', 'delegation_revoked'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE complaint_access_logs DROP CONSTRAINT IF EXISTS complaint_access_logs_complaint_required');
        DB::statement('ALTER TABLE complaint_access_logs ALTER COLUMN complaint_id SET NOT NULL');
    }
};
