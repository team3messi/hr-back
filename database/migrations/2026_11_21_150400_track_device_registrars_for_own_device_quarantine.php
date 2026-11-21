<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Security audit G-45 (H-04: nobody acts on their own records): a device punch for an employee whose user registered
 * the device, or last changed its allow-list, is quarantined ('own_device') until ANOTHER HR member releases it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_devices', function (Blueprint $table) {
            $table->foreignUuid('registered_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('allowed_ips_changed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE attendance_punches DROP CONSTRAINT attendance_punches_quarantine_reason;
            ALTER TABLE attendance_punches ADD CONSTRAINT attendance_punches_quarantine_reason
                CHECK (quarantine_reason IS NULL OR quarantine_reason IN ('backdated', 'future', 'own_device'));
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE attendance_punches DROP CONSTRAINT attendance_punches_quarantine_reason;
            ALTER TABLE attendance_punches ADD CONSTRAINT attendance_punches_quarantine_reason
                CHECK (quarantine_reason IS NULL OR quarantine_reason IN ('backdated', 'future'));
        SQL);
        Schema::table('attendance_devices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('allowed_ips_changed_by_user_id');
            $table->dropConstrainedForeignId('registered_by_user_id');
        });
    }
};
