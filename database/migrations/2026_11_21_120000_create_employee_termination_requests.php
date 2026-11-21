<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 9 / V19: HR prepares the termination of a protected account holder (HR member, system admin, CEO, Deputy CEO);
 * the CEO or the Deputy CEO approves it (never the subject), and only then is the employee terminated and the account
 * closed. One pending request per employee.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_termination_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $table->date('terminated_at');
            $table->text('termination_reason');
            $table->foreignUuid('requested_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('status', 16); // pending | approved | rejected | cancelled
            $table->foreignUuid('decided_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index('employee_id');
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE employee_termination_requests ADD CONSTRAINT employee_termination_requests_status
                CHECK (status IN ('pending', 'approved', 'rejected', 'cancelled'));
            CREATE UNIQUE INDEX employee_termination_requests_one_pending ON employee_termination_requests (employee_id)
                WHERE status = 'pending';
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_termination_requests');
    }
};
