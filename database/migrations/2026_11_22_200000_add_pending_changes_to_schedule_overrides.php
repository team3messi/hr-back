<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Security audit (H-32 bypass via PATCH, 2026-11-22): an edit of an APPLIED override that needs a second person must not
 * change what applies until it is approved. The proposed values (dates, schedule, scope, targets) are stored here; the
 * applied row keeps applying; approval copies them onto the row, a new edit replaces them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schedule_overrides', function (Blueprint $table) {
            $table->jsonb('pending_changes')->nullable();
            $table->foreignUuid('pending_changes_requested_by_user_id')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->timestampTz('pending_changes_requested_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('schedule_overrides', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pending_changes_requested_by_user_id');
            $table->dropColumn(['pending_changes', 'pending_changes_requested_at']);
        });
    }
};
