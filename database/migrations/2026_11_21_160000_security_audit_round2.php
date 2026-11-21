<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Security audit round 2 (SECURITY_AUDIT.md):
 * - G-46: a new device, and any allowed-IP change, is PENDING until a second person approves it; until then every punch
 *   from it is quarantined. Existing devices are treated as approved (they were registered before this rule).
 * - H-30 (owner; lead's interpretation): a complaint in the department_manager channel always has its frozen routing
 *   manager. Legacy rows without one move to the HR channel first (owner decision: legacy = HR channel).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_devices', function (Blueprint $table) {
            $table->string('approval_status', 16)->default('approved'); // pending | approved
            $table->foreignUuid('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('approved_at')->nullable();
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE attendance_devices ADD CONSTRAINT attendance_devices_approval_status
                CHECK (approval_status IN ('pending', 'approved'));
            ALTER TABLE attendance_punches DROP CONSTRAINT attendance_punches_quarantine_reason;
            ALTER TABLE attendance_punches ADD CONSTRAINT attendance_punches_quarantine_reason
                CHECK (quarantine_reason IS NULL OR quarantine_reason IN ('backdated', 'future', 'own_device', 'device_pending'));

            ALTER TABLE complaints DISABLE TRIGGER complaints_guard;
            UPDATE complaints SET channel = 'hr'
                WHERE channel = 'department_manager' AND routing_manager_employee_id IS NULL AND status <> 'closed';
            ALTER TABLE complaints ENABLE TRIGGER complaints_guard;
            -- Closed legacy rows keep their history; the rule applies to every row going forward.
            ALTER TABLE complaints ADD CONSTRAINT complaints_department_manager_has_routing_manager
                CHECK (channel <> 'department_manager' OR routing_manager_employee_id IS NOT NULL OR status = 'closed') NOT VALID;
            ALTER TABLE complaints VALIDATE CONSTRAINT complaints_department_manager_has_routing_manager;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE complaints DROP CONSTRAINT IF EXISTS complaints_department_manager_has_routing_manager;
            ALTER TABLE attendance_punches DROP CONSTRAINT attendance_punches_quarantine_reason;
            ALTER TABLE attendance_punches ADD CONSTRAINT attendance_punches_quarantine_reason
                CHECK (quarantine_reason IS NULL OR quarantine_reason IN ('backdated', 'future', 'own_device'));
            ALTER TABLE attendance_devices DROP CONSTRAINT IF EXISTS attendance_devices_approval_status;
        SQL);
        Schema::table('attendance_devices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('approved_by_user_id');
            $table->dropColumn(['approval_status', 'approved_at']);
        });
    }
};
