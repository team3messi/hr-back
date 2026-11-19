<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Configurable leave types (R2). Rules are typed columns so they can be validated and documented.
        Schema::create('leave_types', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('code', 32)->nullable()->unique(); // system types: annual, sick, unpaid, maternity, hourly
            $table->string('name_ar')->unique();
            $table->string('name_en')->nullable();
            $table->string('unit', 10);          // days | minutes
            $table->string('counting', 16);      // working_days | calendar_days
            $table->string('balance_mode', 20);  // accrual_monthly | annual_grant | monthly_quota | none
            $table->boolean('allows_half_day')->default(false);
            $table->decimal('carry_over_max', 6, 2)->nullable(); // null = no carry-over
            $table->decimal('max_per_request', 8, 2)->nullable();
            $table->decimal('fixed_per_request', 8, 2)->nullable();
            $table->unsignedSmallInteger('min_per_request_minutes')->nullable();
            $table->unsignedSmallInteger('max_per_request_minutes')->nullable();
            $table->unsignedSmallInteger('step_minutes')->nullable(); // hourly leave granularity (E11: 15)
            $table->string('gender', 16)->nullable();
            $table->decimal('attachment_required_over', 6, 2)->nullable(); // required when the request is longer (0 = always)
            $table->foreignUuid('attachment_document_type_id')->nullable()->constrained('document_types')->nullOnDelete(); // D5
            $table->boolean('attachment_restricted')->default(false); // D6 / E5: managers can't open
            $table->unsignedSmallInteger('min_notice_working_days')->nullable();
            $table->unsignedSmallInteger('late_submission_working_days')->nullable();
            $table->boolean('same_day_only')->default(false);
            $table->boolean('start_after_today')->default(false);
            $table->boolean('is_active')->default(true)->index();
            $table->boolean('is_system')->default(false);
            $table->timestamps();
        });

        Schema::create('leave_entitlement_defaults', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('leave_type_id')->constrained('leave_types')->cascadeOnDelete();
            $table->string('employment_type', 32);
            $table->decimal('amount', 8, 2); // days, or minutes for hourly leave
            $table->timestamps();

            $table->unique(['leave_type_id', 'employment_type']);
        });

        Schema::create('employee_leave_entitlements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignUuid('leave_type_id')->constrained('leave_types')->restrictOnDelete();
            $table->decimal('amount', 8, 2);
            $table->date('effective_from');
            $table->text('reason')->nullable();
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['employee_id', 'leave_type_id', 'effective_from']);
        });

        Schema::create('leave_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignUuid('leave_type_id')->constrained('leave_types')->restrictOnDelete();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('day_part', 16)->default('full'); // full | first_half | second_half
            $table->time('starts_at')->nullable(); // hourly leave only
            $table->time('ends_at')->nullable();
            $table->decimal('amount', 8, 2);
            $table->text('reason')->nullable(); // E5: hidden from managers for restricted types
            $table->string('status', 20)->index();
            $table->foreignUuid('submitted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('recorded_by_hr')->default(false);
            $table->date('original_ends_on')->nullable(); // set when shortened
            $table->timestamps();

            $table->index(['employee_id', 'starts_on']);
        });

        // Append-only ledger of credits and manual moves (consumption lives in leave_request_days).
        Schema::create('leave_balance_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignUuid('leave_type_id')->constrained('leave_types')->restrictOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedSmallInteger('month')->nullable();
            $table->string('kind', 24); // opening | accrual | grant | carry_over | carry_over_forfeit | adjustment | correction_refund
            $table->decimal('amount', 8, 2); // signed
            $table->date('effective_on');
            $table->text('reason')->nullable();
            $table->foreignUuid('leave_request_id')->nullable()->constrained('leave_requests')->restrictOnDelete();
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users')->nullOnDelete(); // null = job
            $table->timestamps();

            $table->index(['employee_id', 'leave_type_id', 'year']);
        });

        // One row per counted day: the source of truth for consumption, overlaps and refunds.
        Schema::create('leave_request_days', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('leave_request_id')->constrained('leave_requests')->cascadeOnDelete();
            $table->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignUuid('leave_type_id')->constrained('leave_types')->restrictOnDelete();
            $table->date('date');
            $table->unsignedSmallInteger('year');
            $table->unsignedSmallInteger('month');
            $table->string('part', 16); // full | first_half | second_half | hours
            $table->decimal('amount', 8, 2);
            $table->boolean('is_active')->default(true); // false once withdrawn / rejected / cancelled / shortened away
            $table->timestamps();

            $table->index(['employee_id', 'leave_type_id', 'year', 'is_active']);
            $table->index(['employee_id', 'date']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE leave_requests
                ADD CONSTRAINT leave_requests_dates CHECK (ends_on >= starts_on);

            -- Jobs are idempotent: one accrual per month, one grant / carry-over / opening per year.
            CREATE UNIQUE INDEX leave_balance_entries_one_accrual
                ON leave_balance_entries (employee_id, leave_type_id, year, month) WHERE kind = 'accrual';
            CREATE UNIQUE INDEX leave_balance_entries_one_yearly
                ON leave_balance_entries (employee_id, leave_type_id, year, kind) WHERE kind IN ('carry_over', 'grant', 'opening');

            -- Database backstop against double-booking the same day (half-day vs full-day clashes are checked in code).
            CREATE UNIQUE INDEX leave_request_days_no_double_booking
                ON leave_request_days (employee_id, date, part) WHERE is_active AND part <> 'hours';

            CREATE OR REPLACE FUNCTION hr_block_changes() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION '% is append-only: % is not allowed', TG_TABLE_NAME, TG_OP;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER leave_balance_entries_no_update_delete
                BEFORE UPDATE OR DELETE ON leave_balance_entries
                FOR EACH ROW EXECUTE FUNCTION hr_block_changes();
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_request_days');
        Schema::dropIfExists('leave_balance_entries');
        Schema::dropIfExists('leave_requests');
        Schema::dropIfExists('employee_leave_entitlements');
        Schema::dropIfExists('leave_entitlement_defaults');
        Schema::dropIfExists('leave_types');
    }
};
