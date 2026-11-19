<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Phase 6 (docs/PHASE_6_PLAN.md): monthly evaluations, department reports, Web Push subscriptions. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('evaluation_criteria', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('code', 48)->unique();
            $table->string('name_ar');
            $table->string('name_en')->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('performance_cycles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->timestampTz('opened_at')->nullable(); // the row may be created early by the month-end alert
            $table->date('deadline_on');    // working day 3 of the next month (setting)
            $table->date('escalation_on');  // the next working day after the deadline
            $table->timestampTz('month_end_alerted_at')->nullable();
            $table->timestampTz('escalated_at')->nullable();
            $table->jsonb('criteria_snapshot')->nullable(); // the criteria active at opening (M4)
            $table->timestamps();

            $table->unique(['year', 'month']);
        });

        Schema::create('department_cycles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('cycle_id')->constrained('performance_cycles')->restrictOnDelete();
            $table->foreignUuid('department_id')->constrained('departments')->restrictOnDelete();
            $table->foreignUuid('manager_employee_id')->nullable()->constrained('employees')->nullOnDelete(); // snapshot
            $table->unsignedInteger('evaluations_total')->default(0);
            $table->unsignedInteger('evaluations_submitted')->default(0);
            $table->timestampTz('report_submitted_at')->nullable();
            $table->timestampTz('completed_at')->nullable(); // both evaluations and the report
            $table->boolean('is_late')->default(false);
            $table->timestampTz('late_flagged_at')->nullable();
            $table->date('last_reminded_on')->nullable();
            $table->timestamps();

            $table->unique(['cycle_id', 'department_id']);
            $table->index('department_id');
        });

        Schema::create('employee_evaluations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('cycle_id')->constrained('performance_cycles')->restrictOnDelete();
            $table->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignUuid('department_id')->constrained('departments')->restrictOnDelete(); // snapshot (last day)
            $table->foreignUuid('evaluator_employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->boolean('evaluated_by_administration')->default(false); // a top-level manager (M2)
            $table->string('status', 16); // draft | submitted | acknowledged | excluded
            $table->text('exclusion_reason')->nullable();
            $table->jsonb('attendance_snapshot')->nullable();
            $table->foreignUuid('submitted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('submitted_at')->nullable();
            $table->timestampTz('acknowledged_at')->nullable();
            $table->timestampTz('acknowledgment_reminded_at')->nullable();
            $table->text('employee_comment')->nullable();
            $table->boolean('is_objection')->default(false);
            $table->timestampTz('commented_at')->nullable();
            $table->text('hr_response')->nullable();
            $table->foreignUuid('hr_responded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('hr_responded_at')->nullable();
            $table->timestampTz('reopened_at')->nullable();
            $table->foreignUuid('reopened_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reopen_reason')->nullable();
            $table->timestamps();

            $table->unique(['cycle_id', 'employee_id']);
            $table->index('employee_id');
            $table->index(['cycle_id', 'department_id', 'status']);
            $table->index('evaluator_employee_id');
        });

        Schema::create('employee_evaluation_scores', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('evaluation_id')->constrained('employee_evaluations')->cascadeOnDelete();
            $table->foreignUuid('criterion_id')->constrained('evaluation_criteria')->restrictOnDelete();
            $table->unsignedTinyInteger('grade'); // 1 (weak) … 5 (excellent), EV1
            $table->timestamps();

            $table->unique(['evaluation_id', 'criterion_id']);
        });

        Schema::create('department_reports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('cycle_id')->constrained('performance_cycles')->restrictOnDelete();
            $table->foreignUuid('department_id')->constrained('departments')->restrictOnDelete();
            $table->jsonb('data')->nullable(); // compiled sections
            $table->timestampTz('compiled_at')->nullable();
            $table->text('manager_notes')->nullable();
            $table->string('status', 16); // draft | submitted
            $table->foreignUuid('submitted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('submitted_at')->nullable();
            $table->timestamps();

            $table->unique(['cycle_id', 'department_id']);
            $table->index('department_id');
        });

        Schema::create('annual_evaluation_summaries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $table->unsignedSmallInteger('year');
            $table->jsonb('criteria_averages');
            $table->decimal('overall_average', 4, 2)->nullable();
            $table->unsignedTinyInteger('overall_grade')->nullable();
            $table->unsignedTinyInteger('months_evaluated')->default(0);
            $table->timestampTz('generated_at');
            $table->timestampTz('locked_at')->nullable();
            $table->timestamps();

            $table->unique(['employee_id', 'year']);
        });

        Schema::create('push_subscriptions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->text('endpoint');
            $table->string('endpoint_hash', 64)->unique(); // sha256 of the endpoint (endpoints are long)
            $table->string('p256dh', 255);
            $table->string('auth', 255);
            $table->text('user_agent')->nullable();
            $table->timestampTz('last_used_at')->nullable();
            $table->timestamps();

            $table->index('user_id');
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE performance_cycles ADD CONSTRAINT performance_cycles_month CHECK (month BETWEEN 1 AND 12);
            ALTER TABLE employee_evaluations ADD CONSTRAINT employee_evaluations_status CHECK (status IN ('draft', 'submitted', 'acknowledged', 'excluded'));
            ALTER TABLE employee_evaluation_scores ADD CONSTRAINT employee_evaluation_scores_grade CHECK (grade BETWEEN 1 AND 5);
            ALTER TABLE department_reports ADD CONSTRAINT department_reports_status CHECK (status IN ('draft', 'submitted'));
        SQL);
    }

    public function down(): void
    {
        foreach (['push_subscriptions', 'annual_evaluation_summaries', 'department_reports', 'employee_evaluation_scores',
            'employee_evaluations', 'department_cycles', 'performance_cycles', 'evaluation_criteria'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
