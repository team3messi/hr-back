<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // T1/T8: registered ZKTeco devices. Pushes from unknown serials are rejected.
        Schema::create('attendance_devices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('serial_number', 64)->unique();
            $table->string('name');
            $table->string('location')->nullable();
            $table->jsonb('allowed_ips')->nullable(); // T8: IP allow-list (office public IP); null = any
            $table->boolean('is_active')->default(true);
            $table->timestampTz('last_seen_at')->nullable();
            $table->timestamps();
        });

        Schema::create('attendance_import_batches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('file_name');
            $table->string('format', 16); // attlog | csv
            $table->unsignedInteger('rows_total')->default(0);
            $table->unsignedInteger('rows_imported')->default(0);
            $table->unsignedInteger('rows_duplicate')->default(0);
            $table->unsignedInteger('rows_unmatched')->default(0);
            $table->unsignedInteger('rows_invalid')->default(0);
            $table->foreignUuid('imported_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // Every punch, from any source. Never deleted (T5: voided instead).
        Schema::create('attendance_punches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('employee_id')->nullable()->constrained('employees')->restrictOnDelete(); // null = unmatched (T8)
            $table->string('fingerprint_id', 32)->nullable(); // null for manual punches of employees without one
            $table->timestampTz('punched_at');
            $table->string('source', 16); // device | import | manual | correction
            $table->foreignUuid('device_id')->nullable()->constrained('attendance_devices')->nullOnDelete();
            $table->foreignUuid('import_batch_id')->nullable()->constrained('attendance_import_batches')->nullOnDelete();
            $table->uuid('fingerprint_correction_id')->nullable(); // FK added below
            $table->jsonb('raw')->nullable();
            $table->text('reason')->nullable(); // manual / correction reason
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('voided_at')->nullable();
            $table->foreignUuid('voided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('void_reason')->nullable();
            $table->timestamps();

            $table->index(['employee_id', 'punched_at']);
            $table->index(['fingerprint_id', 'punched_at']);
        });

        // One computed row per employee per date (T9).
        Schema::create('attendance_days', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $table->date('date');
            $table->string('status', 16); // present | absent | incomplete | on_leave | holiday | weekend | not_scheduled
            $table->boolean('is_excused')->default(false); // absence covered by leave / approved correction
            $table->timestampTz('scheduled_start')->nullable();
            $table->timestampTz('scheduled_end')->nullable();
            $table->timestampTz('first_in')->nullable();
            $table->timestampTz('last_out')->nullable();
            $table->unsignedInteger('worked_minutes')->nullable(); // null when unknown (incomplete, T4)
            $table->unsignedInteger('late_minutes')->default(0);
            $table->unsignedInteger('early_leave_minutes')->default(0);
            $table->unsignedInteger('overtime_minutes')->default(0);
            $table->unsignedInteger('covered_by_leave_minutes')->default(0);
            $table->foreignUuid('work_schedule_id')->nullable()->constrained('work_schedules')->nullOnDelete();
            $table->timestampTz('computed_at');
            $table->timestamps();

            $table->unique(['employee_id', 'date']);
            $table->index(['date', 'status']);
        });

        // T3: the monthly lateness warning is sent once per employee per month.
        Schema::create('attendance_lateness_warnings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedSmallInteger('month');
            $table->unsignedInteger('minutes_at_warning');
            $table->timestampTz('sent_at');
            $table->timestamps();

            $table->unique(['employee_id', 'year', 'month']);
        });

        // T7: fingerprint-correction requests (approval engine subject, request type fingerprint_correction).
        Schema::create('fingerprint_corrections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $table->date('date');
            $table->time('requested_in')->nullable();
            $table->time('requested_out')->nullable();
            $table->boolean('requested_out_next_day')->default(false); // night shift check-out after midnight
            $table->text('reason');
            $table->string('status', 20)->index(); // pending | approved | rejected | cancelled
            $table->foreignUuid('submitted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['employee_id', 'date']);
        });

        Schema::table('attendance_punches', function (Blueprint $table) {
            $table->foreign('fingerprint_correction_id')->references('id')->on('fingerprint_corrections')->nullOnDelete();
        });

        DB::unprepared(<<<'SQL'
            -- T8: duplicate punches (same fingerprint ID and time) are ignored; manual/correction punches are exempt.
            CREATE UNIQUE INDEX attendance_punches_no_duplicates
                ON attendance_punches (fingerprint_id, punched_at) WHERE source IN ('device', 'import') AND fingerprint_id IS NOT NULL;
            -- T7: one open/approved correction per employee and date.
            CREATE UNIQUE INDEX fingerprint_corrections_one_per_day
                ON fingerprint_corrections (employee_id, date) WHERE status IN ('pending', 'approved');
            ALTER TABLE fingerprint_corrections
                ADD CONSTRAINT fingerprint_corrections_something CHECK (requested_in IS NOT NULL OR requested_out IS NOT NULL);
        SQL);
    }

    public function down(): void
    {
        Schema::table('attendance_punches', fn (Blueprint $table) => $table->dropForeign(['fingerprint_correction_id']));
        Schema::dropIfExists('fingerprint_corrections');
        Schema::dropIfExists('attendance_lateness_warnings');
        Schema::dropIfExists('attendance_days');
        Schema::dropIfExists('attendance_punches');
        Schema::dropIfExists('attendance_import_batches');
        Schema::dropIfExists('attendance_devices');
    }
};
