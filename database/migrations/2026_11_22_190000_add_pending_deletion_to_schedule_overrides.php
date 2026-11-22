<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 10 (owner, 2026-11-22): deleting a schedule override that covers a past date, or today after any target's workday
 * started, waits for a second person. While the deletion is pending the override keeps applying (approval_status stays
 * 'approved'); approving the deletion removes it. Future-only overrides are still deleted at once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schedule_overrides', function (Blueprint $table) {
            $table->foreignUuid('deletion_requested_by_user_id')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->timestampTz('deletion_requested_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('schedule_overrides', function (Blueprint $table) {
            $table->dropConstrainedForeignId('deletion_requested_by_user_id');
            $table->dropColumn('deletion_requested_at');
        });
    }
};
