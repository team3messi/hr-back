<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * V53: the employee's year-end choice for an annual leave type's remaining days: carry them over to the next
 * year, or take them as a payout (HR approves). One row per employee, type and year. `days` and `status` are
 * filled when the year is closed; a missing choice becomes a payout (`chosen_by_user_id` null).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_year_end_choices', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('employee_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('leave_type_id')->constrained()->restrictOnDelete();
            $table->smallInteger('year');
            $table->string('choice', 16); // carry_over | payout
            $table->foreignUuid('chosen_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('chosen_at')->nullable();
            $table->decimal('days', 8, 2)->nullable();
            $table->string('status', 16)->nullable(); // payouts: pending | approved | rejected
            $table->foreignUuid('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->timestamps();

            $table->unique(['employee_id', 'leave_type_id', 'year']);
            $table->index(['status', 'year']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_year_end_choices');
    }
};
