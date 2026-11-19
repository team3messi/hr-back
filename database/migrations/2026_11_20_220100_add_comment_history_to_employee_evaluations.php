<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Owner decision (2026-11-20): on reopen, the employee's comment/objection and HR's response move to a history
// (kept, never shown as applying to the new grades) and the employee gets a fresh comment window.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_evaluations', function (Blueprint $table) {
            $table->jsonb('comment_history')->nullable(); // [{comment, is_objection, commented_at, hr_response, hr_responded_at, reopened_at}]
        });
    }

    public function down(): void
    {
        Schema::table('employee_evaluations', fn (Blueprint $table) => $table->dropColumn('comment_history'));
    }
};
