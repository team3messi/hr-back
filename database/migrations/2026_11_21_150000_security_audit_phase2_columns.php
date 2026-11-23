<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Security review, second round (docs/security/audit-2026-11.md):
 * - G-41: an email change is pending until the NEW address confirms it; reset links are blocked for 72 h after a change.
 * - G-04 / H-16: device punches outside the accepted time window are quarantined until HR releases or voids them.
 * - G-07 + G-40: the department manager who receives a normal complaint is frozen at filing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('pending_email', 255)->nullable();
            $table->char('pending_email_token_hash', 64)->nullable()->index();
            $table->timestampTz('pending_email_expires_at')->nullable();
            $table->timestampTz('email_changed_at')->nullable();
        });

        Schema::table('attendance_punches', function (Blueprint $table) {
            $table->timestampTz('quarantined_at')->nullable();
            $table->string('quarantine_reason', 32)->nullable(); // backdated | future
            $table->timestampTz('quarantine_released_at')->nullable();
            $table->foreignUuid('quarantine_released_by_user_id')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::table('complaints', function (Blueprint $table) {
            $table->foreignUuid('routing_manager_employee_id')->nullable()->constrained('employees')->nullOnDelete();
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE attendance_punches ADD CONSTRAINT attendance_punches_quarantine_reason
                CHECK (quarantine_reason IS NULL OR quarantine_reason IN ('backdated', 'future'));
            CREATE INDEX attendance_punches_quarantine_queue ON attendance_punches (quarantined_at)
                WHERE quarantined_at IS NOT NULL AND quarantine_released_at IS NULL AND voided_at IS NULL;

            -- The frozen routing manager is written at filing only (like routing_department_id).
            CREATE OR REPLACE FUNCTION hr_complaints_routing_manager_frozen() RETURNS trigger AS $$
            BEGIN
                IF NEW.routing_manager_employee_id IS DISTINCT FROM OLD.routing_manager_employee_id
                    AND NOT (OLD.routing_manager_employee_id IS NOT NULL AND NEW.routing_manager_employee_id IS NULL) THEN
                    RAISE EXCEPTION 'complaints: the routing manager is frozen at filing';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER complaints_routing_manager_frozen BEFORE UPDATE OF routing_manager_employee_id ON complaints
                FOR EACH ROW EXECUTE FUNCTION hr_complaints_routing_manager_frozen();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS complaints_routing_manager_frozen ON complaints; DROP FUNCTION IF EXISTS hr_complaints_routing_manager_frozen(); DROP INDEX IF EXISTS attendance_punches_quarantine_queue;');
        Schema::table('complaints', fn (Blueprint $table) => $table->dropConstrainedForeignId('routing_manager_employee_id'));
        Schema::table('attendance_punches', function (Blueprint $table) {
            $table->dropConstrainedForeignId('quarantine_released_by_user_id');
            $table->dropColumn(['quarantined_at', 'quarantine_reason', 'quarantine_released_at']);
        });
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['pending_email', 'pending_email_token_hash', 'pending_email_expires_at', 'email_changed_at']));
    }
};
