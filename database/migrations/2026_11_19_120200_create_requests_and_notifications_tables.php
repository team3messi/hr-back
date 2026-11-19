<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('request_attachments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuidMorphs('attachable'); // leave_request | administrative_need | fault_report
            $table->string('file_path');
            $table->string('original_name');
            $table->string('mime_type', 128);
            $table->unsignedBigInteger('size_bytes');
            $table->boolean('restricted')->default(false); // D6 / E5: managers can't open (e.g. medical reports)
            $table->foreignUuid('uploaded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('employee_document_id')->nullable()->constrained('employee_documents')->nullOnDelete(); // D5 copy
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('administrative_needs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $table->string('title');
            $table->text('description');
            $table->string('status', 20)->index();
            $table->text('completion_note')->nullable();
            $table->foreignUuid('completed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('completed_at')->nullable();
            $table->foreignUuid('submitted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('employee_id');
        });

        Schema::create('fault_reports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('reporter_employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignUuid('reported_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('department_id')->constrained('departments')->restrictOnDelete(); // reporter's department at report time
            $table->string('item_text');
            $table->string('location')->nullable();
            $table->text('description');
            $table->string('status', 24)->index(); // open | in_progress | resolved | closed_not_fault
            $table->text('status_note')->nullable();
            $table->foreignUuid('handled_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('resolved_at')->nullable();
            $table->timestamps();

            $table->index('reporter_employee_id');
            $table->index('department_id');
        });

        Schema::create('fault_report_status_changes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('fault_report_id')->constrained('fault_reports')->cascadeOnDelete();
            $table->string('from_status', 24)->nullable();
            $table->string('to_status', 24);
            $table->text('note')->nullable();
            $table->foreignUuid('changed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('occurred_at');

            $table->index('fault_report_id');
        });

        // Laravel database notifications (in-app), with UUID notifiable keys.
        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->uuidMorphs('notifiable');
            $table->jsonb('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });

        // E7: each account remembers its language (emails and notifications use it).
        Schema::table('users', function (Blueprint $table) {
            $table->string('locale', 5)->default('ar')->after('email');
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('locale'));
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('fault_report_status_changes');
        Schema::dropIfExists('fault_reports');
        Schema::dropIfExists('administrative_needs');
        Schema::dropIfExists('request_attachments');
    }
};
