<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Phase 7 (docs/PHASE_7_PLAN.md): letters (thank-you, warnings), contract renewals, circulars, memos, issues. */
return new class extends Migration
{
    public function up(): void
    {
        // System document types created by code (thank-you letter, warning, contract letter) get a stable code.
        Schema::table('document_types', function (Blueprint $table) {
            $table->string('code', 48)->nullable()->unique();
        });

        // Letters attach different kinds of files to one record (evidence / employee response / signed copy) with
        // different visibility; null for the earlier request types.
        Schema::table('request_attachments', function (Blueprint $table) {
            $table->string('purpose', 24)->nullable();
            $table->index(['attachable_type', 'attachable_id', 'purpose']);
        });

        Schema::create('letter_templates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('kind', 32); // thank_you | warning_note | warning | final_warning | contract_renewal | contract_non_renewal
            $table->string('name_ar');
            $table->string('name_en')->nullable();
            $table->text('body_ar');  // placeholders such as {{employee_name}} {{date}} {{number}}
            $table->text('body_en')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignUuid('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('thank_you_letters', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('number', 32)->nullable()->unique(); // TL-YYYY-NNNN, assigned at issue
            $table->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignUuid('template_id')->nullable()->constrained('letter_templates')->nullOnDelete();
            $table->string('subject');
            $table->text('body'); // frozen at issue
            $table->string('status', 16); // draft | issued | cancelled
            $table->foreignUuid('drafted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete(); // the CEO
            $table->timestampTz('issued_at')->nullable();
            $table->timestampTz('acknowledged_at')->nullable();
            $table->foreignUuid('acknowledged_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('employee_document_id')->nullable()->constrained('employee_documents')->nullOnDelete();
            $table->timestamps();

            $table->index(['employee_id', 'status']);
        });

        Schema::create('warnings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('number', 32)->nullable()->unique(); // WR-YYYY-NNNN, assigned at approval
            $table->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $table->string('source', 16); // manager | hr
            $table->foreignUuid('recommended_by_employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('incident_date');
            $table->text('description');
            $table->string('status', 24); // recommended | recorded | awaiting_proposal | proposed | approved | rejected | informed
            $table->foreignUuid('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('recorded_at')->nullable();
            $table->date('response_due_on')->nullable(); // recorded + 3 working days
            $table->text('employee_response')->nullable();
            $table->timestampTz('responded_at')->nullable();
            $table->string('proposed_level', 16)->nullable(); // note | warning | final_warning
            $table->text('proposal_text')->nullable();
            $table->foreignUuid('proposed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('proposed_at')->nullable();
            $table->string('decision', 16)->nullable(); // approved | rejected
            $table->text('decision_note')->nullable();
            $table->foreignUuid('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('decided_at')->nullable();
            $table->text('body')->nullable(); // the letter text, frozen at approval
            $table->timestampTz('informed_at')->nullable();
            $table->foreignUuid('informed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('employee_document_id')->nullable()->constrained('employee_documents')->nullOnDelete();
            $table->timestamps();

            $table->index(['employee_id', 'status']);
            $table->index(['status', 'response_due_on']);
        });

        Schema::create('contract_renewal_cases', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('contract_id')->unique()->constrained('contracts')->restrictOnDelete();
            $table->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $table->date('ends_on');
            $table->timestampTz('alerted_at');
            $table->date('decision_due_on'); // alert + 5 working days
            $table->string('status', 32); // awaiting_recommendation | awaiting_decision | decided | informed | cancelled
            $table->string('hr_recommendation', 16)->nullable(); // renew | not_renew
            $table->text('hr_notes')->nullable();
            $table->foreignUuid('recommended_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('recommended_at')->nullable();
            $table->string('decision', 16)->nullable(); // renew | not_renew
            $table->text('decision_note')->nullable();
            $table->foreignUuid('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('decided_at')->nullable();
            $table->timestampTz('informed_at')->nullable();
            $table->foreignUuid('informed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('informed_note')->nullable();
            $table->foreignUuid('new_contract_id')->nullable()->constrained('contracts')->nullOnDelete();
            $table->foreignUuid('letter_document_id')->nullable()->constrained('employee_documents')->nullOnDelete(); // archived CL- letter
            $table->date('last_reminded_on')->nullable();
            $table->timestamps();

            $table->index(['status', 'decision_due_on']);
            $table->index('employee_id');
        });

        Schema::create('circulars', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('number', 32)->unique(); // CR-YYYY-NNNN
            $table->foreignUuid('author_user_id')->constrained('users')->restrictOnDelete();
            $table->string('scope', 24); // department | department_heads | all_employees | departments
            $table->foreignUuid('department_id')->nullable()->constrained('departments')->restrictOnDelete();
            $table->jsonb('department_ids')->nullable(); // scope = departments
            $table->boolean('requires_acknowledgment')->default(false);
            $table->string('title');
            $table->text('body');
            $table->timestampTz('published_at');
            $table->timestampTz('withdrawn_at')->nullable();
            $table->foreignUuid('withdrawn_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('withdraw_reason')->nullable();
            $table->timestamps();

            $table->index('published_at');
        });

        Schema::create('circular_recipients', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('circular_id')->constrained('circulars')->restrictOnDelete();
            $table->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignUuid('department_id')->nullable()->constrained('departments')->nullOnDelete(); // snapshot, for the monthly report
            $table->timestampTz('read_at')->nullable();
            $table->timestampTz('acknowledged_at')->nullable();
            $table->timestampTz('last_reminded_at')->nullable();
            $table->timestamps();

            $table->unique(['circular_id', 'employee_id']);
            $table->index('employee_id');
            $table->index(['department_id', 'acknowledged_at']);
        });

        Schema::create('issues', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('number', 32)->unique();
            $table->foreignUuid('reporter_employee_id')->constrained('employees')->restrictOnDelete();
            $table->uuid('memo_id')->nullable(); // FK below
            $table->string('title');
            $table->text('description');
            $table->string('status', 16); // open | in_progress | resolved | closed
            $table->text('status_note')->nullable();
            $table->foreignUuid('handled_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index('reporter_employee_id');
        });

        Schema::create('issue_status_changes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('issue_id')->constrained('issues')->cascadeOnDelete();
            $table->string('from_status', 16)->nullable();
            $table->string('to_status', 16);
            $table->text('note')->nullable();
            $table->foreignUuid('changed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at');

            $table->index('issue_id');
        });

        Schema::create('memos', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('number', 32)->unique(); // MM-YYYY-NNNN
            $table->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignUuid('submitted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 16); // leave | problem
            $table->string('subject');
            $table->text('body');
            $table->foreignUuid('leave_type_id')->nullable()->constrained('leave_types')->restrictOnDelete();
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->time('starts_at')->nullable(); // hourly leave
            $table->time('ends_at')->nullable();
            $table->string('status', 16); // pending | converted | rejected | cancelled
            $table->foreignUuid('converted_leave_request_id')->nullable()->constrained('leave_requests')->nullOnDelete();
            $table->foreignUuid('converted_issue_id')->nullable()->constrained('issues')->nullOnDelete();
            $table->timestamps();

            $table->index(['employee_id', 'status']);
        });

        Schema::table('issues', function (Blueprint $table) {
            $table->foreign('memo_id')->references('id')->on('memos')->nullOnDelete();
        });

        DB::unprepared(<<<'SQL'
            CREATE UNIQUE INDEX letter_templates_one_active_per_kind ON letter_templates (kind) WHERE is_active;
            ALTER TABLE warnings ADD CONSTRAINT warnings_proposed_level CHECK (proposed_level IS NULL OR proposed_level IN ('note', 'warning', 'final_warning'));
            ALTER TABLE contract_renewal_cases ADD CONSTRAINT contract_renewal_cases_choices CHECK (
                (hr_recommendation IS NULL OR hr_recommendation IN ('renew', 'not_renew'))
                AND (decision IS NULL OR decision IN ('renew', 'not_renew'))
            );
            ALTER TABLE request_attachments ADD CONSTRAINT request_attachments_purpose CHECK (purpose IS NULL OR purpose IN ('evidence', 'response', 'signed_copy'));
            ALTER TABLE memos ADD CONSTRAINT memos_type CHECK (type IN ('leave', 'problem'));
            ALTER TABLE memos ADD CONSTRAINT memos_leave_fields CHECK (type <> 'leave' OR (leave_type_id IS NOT NULL AND starts_on IS NOT NULL AND ends_on IS NOT NULL AND ends_on >= starts_on));
        SQL);
    }

    public function down(): void
    {
        Schema::table('issues', fn (Blueprint $table) => $table->dropForeign(['memo_id']));
        foreach (['memos', 'issue_status_changes', 'issues', 'circular_recipients', 'circulars', 'contract_renewal_cases',
            'warnings', 'thank_you_letters', 'letter_templates'] as $table) {
            Schema::dropIfExists($table);
        }
        if (Schema::hasColumn('request_attachments', 'purpose')) {
            Schema::table('request_attachments', function (Blueprint $table) {
                $table->dropIndex(['attachable_type', 'attachable_id', 'purpose']);
                $table->dropColumn('purpose');
            });
        }
        if (Schema::hasColumn('document_types', 'code')) {
            Schema::table('document_types', fn (Blueprint $table) => $table->dropColumn('code'));
        }
    }
};
