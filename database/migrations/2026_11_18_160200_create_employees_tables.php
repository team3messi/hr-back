<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employees', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('employee_number', 32)->unique();
            $table->string('fingerprint_id', 32)->nullable()->unique();
            $table->string('full_name_ar');
            $table->string('full_name_en')->nullable();
            $table->string('gender', 16);
            $table->date('date_of_birth')->nullable();
            $table->string('national_id_number', 32)->nullable()->unique();
            $table->string('phone', 32)->nullable();
            $table->string('email')->nullable()->unique();
            $table->text('address')->nullable();
            $table->string('photo_path')->nullable();
            $table->foreignUuid('department_id')->constrained('departments')->restrictOnDelete();
            $table->foreignUuid('job_title_id')->constrained('job_titles')->restrictOnDelete();
            $table->date('hire_date');
            $table->string('employment_type', 32)->index();
            $table->string('status', 16)->default('active')->index();
            $table->date('terminated_at')->nullable();
            $table->text('termination_reason')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index('department_id');
            $table->index('job_title_id');
        });

        Schema::table('departments', function (Blueprint $table) {
            $table->foreign('manager_employee_id')->references('id')->on('employees')->nullOnDelete();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreign('employee_id')->references('id')->on('employees')->restrictOnDelete();
        });

        Schema::create('employee_job_history', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignUuid('department_id')->constrained('departments')->restrictOnDelete();
            $table->foreignUuid('job_title_id')->constrained('job_titles')->restrictOnDelete();
            $table->date('started_on');
            $table->date('ended_on')->nullable();
            $table->foreignUuid('changed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['employee_id', 'started_on']);
        });

        Schema::create('contracts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $table->string('type', 32);
            $table->date('starts_on');
            $table->date('ends_on')->nullable()->index();
            $table->string('file_path')->nullable();
            $table->string('file_original_name')->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['employee_id', 'starts_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contracts');
        Schema::dropIfExists('employee_job_history');
        Schema::table('users', fn (Blueprint $table) => $table->dropForeign(['employee_id']));
        Schema::table('departments', fn (Blueprint $table) => $table->dropForeign(['manager_employee_id']));
        Schema::dropIfExists('employees');
    }
};
