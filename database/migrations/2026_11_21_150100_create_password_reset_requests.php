<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Security audit H-01: an account without an email can only get a temporary password through a request that HR
 * submits and the CEO or the Deputy CEO approves (never the subject). The password is generated at approval and shown
 * once to the APPROVER; nothing secret is stored here. One pending request per account.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('password_reset_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('requested_by_user_id')->constrained('users')->restrictOnDelete();
            $table->text('reason')->nullable();
            $table->string('status', 16);
            $table->foreignUuid('decided_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE password_reset_requests ADD CONSTRAINT password_reset_requests_status
                CHECK (status IN ('pending', 'approved', 'rejected', 'cancelled'));
            CREATE UNIQUE INDEX password_reset_requests_one_pending ON password_reset_requests (user_id) WHERE status = 'pending';
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('password_reset_requests');
    }
};
