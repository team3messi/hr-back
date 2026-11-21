<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Security audit H-31 (owner, 2026-11-21): a company-wide schedule override that covers PAST dates (it would erase
 * lateness / absences already recorded) waits for a second person (another HR member, the CEO or the Deputy). Future-only
 * overrides stay approved at once. Existing rows are approved.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schedule_overrides', function (Blueprint $table) {
            $table->string('approval_status', 16)->default('approved');
            $table->foreignUuid('requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('approved_at')->nullable();
        });

        DB::statement("ALTER TABLE schedule_overrides ADD CONSTRAINT schedule_overrides_approval_status CHECK (approval_status IN ('pending', 'approved'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE schedule_overrides DROP CONSTRAINT IF EXISTS schedule_overrides_approval_status');
        Schema::table('schedule_overrides', function (Blueprint $table) {
            $table->dropConstrainedForeignId('approved_by_user_id');
            $table->dropConstrainedForeignId('requested_by_user_id');
            $table->dropColumn(['approval_status', 'approved_at']);
        });
    }
};
