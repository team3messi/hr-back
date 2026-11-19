<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_schedules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name_ar')->unique();
            $table->string('name_en')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
        });

        Schema::create('work_schedule_days', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('work_schedule_id')->constrained('work_schedules')->cascadeOnDelete();
            // 0 = Sunday ... 6 = Saturday (Carbon::dayOfWeek).
            $table->unsignedSmallInteger('weekday');
            $table->time('starts_at');
            $table->time('ends_at');
            // Night shift: ends on the next calendar day; the shift belongs to the day it starts.
            $table->boolean('crosses_midnight')->default(false);
            $table->timestamps();

            $table->unique(['work_schedule_id', 'weekday']);
        });

        Schema::create('schedule_assignments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('work_schedule_id')->constrained('work_schedules')->restrictOnDelete();
            $table->string('scope', 16); // company | department | employee
            $table->foreignUuid('department_id')->nullable()->constrained('departments')->restrictOnDelete();
            $table->foreignUuid('employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->timestamps();

            $table->index(['scope', 'effective_from']);
            $table->index(['department_id', 'effective_from']);
            $table->index(['employee_id', 'effective_from']);
        });

        Schema::create('schedule_overrides', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('work_schedule_id')->constrained('work_schedules')->restrictOnDelete();
            $table->string('name_ar');
            $table->string('name_en')->nullable();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->boolean('applies_to_everyone')->default(true);
            $table->timestamps();

            $table->index(['starts_on', 'ends_on']);
        });

        Schema::create('schedule_override_targets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('schedule_override_id')->constrained('schedule_overrides')->cascadeOnDelete();
            $table->foreignUuid('department_id')->nullable()->constrained('departments')->restrictOnDelete();
            $table->foreignUuid('employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('holidays', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name_ar');
            $table->string('name_en')->nullable();
            $table->date('starts_on');
            $table->date('ends_on');
            // Fixed-date holidays (e.g. 1 January) can repeat every year.
            $table->boolean('repeats_yearly')->default(false);
            $table->timestamps();

            $table->index(['starts_on', 'ends_on']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE work_schedule_days
                ADD CONSTRAINT work_schedule_days_weekday_range CHECK (weekday BETWEEN 0 AND 6);
            ALTER TABLE schedule_assignments
                ADD CONSTRAINT schedule_assignments_scope_target CHECK (
                    (scope = 'company' AND department_id IS NULL AND employee_id IS NULL)
                    OR (scope = 'department' AND department_id IS NOT NULL AND employee_id IS NULL)
                    OR (scope = 'employee' AND employee_id IS NOT NULL AND department_id IS NULL)
                ),
                ADD CONSTRAINT schedule_assignments_dates CHECK (effective_to IS NULL OR effective_to >= effective_from);
            ALTER TABLE schedule_overrides
                ADD CONSTRAINT schedule_overrides_dates CHECK (ends_on >= starts_on);
            ALTER TABLE schedule_override_targets
                ADD CONSTRAINT schedule_override_targets_one_target CHECK (
                    (department_id IS NOT NULL) <> (employee_id IS NOT NULL)
                );
            ALTER TABLE holidays
                ADD CONSTRAINT holidays_dates CHECK (ends_on >= starts_on);
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('holidays');
        Schema::dropIfExists('schedule_override_targets');
        Schema::dropIfExists('schedule_overrides');
        Schema::dropIfExists('schedule_assignments');
        Schema::dropIfExists('work_schedule_days');
        Schema::dropIfExists('work_schedules');
    }
};
