<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Owner decision (2026-11-20): HR may dismiss a manager's warning recommendation before recording it, with a reason.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('warnings', function (Blueprint $table) {
            $table->foreignUuid('dismissed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('dismissed_at')->nullable();
            $table->text('dismiss_reason')->nullable();
        });

        DB::statement("ALTER TABLE warnings ADD CONSTRAINT warnings_status CHECK (status IN ('recommended', 'recorded', 'awaiting_proposal', 'proposed', 'approved', 'rejected', 'informed', 'dismissed'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE warnings DROP CONSTRAINT IF EXISTS warnings_status');

        Schema::table('warnings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('dismissed_by_user_id');
            $table->dropColumn(['dismissed_at', 'dismiss_reason']);
        });
    }
};
