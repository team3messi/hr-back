<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Templates edited by Administration (D1). Changes affect NEW requests only (instances snapshot their steps).
        Schema::create('approval_chains', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('request_type', 40)->unique(); // leave | administrative_need | (later) store_item, fingerprint_correction
            $table->string('name_ar');
            $table->string('name_en')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('approval_chain_steps', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('approval_chain_id')->constrained('approval_chains')->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('approver_kind', 32); // department_manager | role
            $table->string('approver_role', 64)->nullable();
            $table->string('label_ar');
            $table->string('label_en')->nullable();
            $table->unsignedSmallInteger('reminder_after_working_days')->nullable();
            $table->unsignedSmallInteger('escalate_after_working_days')->nullable();
            $table->timestamps();

            $table->unique(['approval_chain_id', 'position']);
        });

        Schema::create('approval_instances', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('subject_type');
            $table->uuid('subject_id');
            $table->string('request_type', 40);
            $table->foreignUuid('approval_chain_id')->nullable()->constrained('approval_chains')->nullOnDelete();
            $table->foreignUuid('requester_employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignUuid('submitted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->index(); // pending | approved | rejected | cancelled | completed
            $table->unsignedSmallInteger('current_position')->nullable();
            $table->timestampTz('submitted_at');
            $table->timestampTz('finished_at')->nullable();
            $table->foreignUuid('cancelled_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('cancel_reason')->nullable();
            $table->timestamps();

            $table->unique(['subject_type', 'subject_id']);
            $table->index(['requester_employee_id', 'status']);
        });

        // Snapshot of the chain steps at submission + the resolved approver and the decision.
        Schema::create('approval_instance_steps', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('approval_instance_id')->constrained('approval_instances')->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('approver_kind', 32);
            $table->string('approver_role', 64)->nullable();
            $table->string('label_ar');
            $table->string('label_en')->nullable();
            $table->unsignedSmallInteger('reminder_after_working_days')->nullable();
            $table->unsignedSmallInteger('escalate_after_working_days')->nullable();
            $table->string('status', 16); // waiting | pending | approved | rejected | skipped
            $table->foreignUuid('assigned_employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->string('assigned_role', 64)->nullable();
            $table->foreignUuid('assigned_department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->unsignedSmallInteger('escalation_level')->default(0);
            $table->timestampTz('activated_at')->nullable();
            $table->timestampTz('remind_at')->nullable();
            $table->timestampTz('escalate_at')->nullable();
            $table->timestampTz('reminded_at')->nullable();
            $table->foreignUuid('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('on_behalf_of_employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->text('note')->nullable();
            $table->timestampTz('decided_at')->nullable();
            $table->string('skip_reason', 64)->nullable();
            $table->timestamps();

            $table->unique(['approval_instance_id', 'position']);
        });

        Schema::create('approval_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('approval_instance_id')->constrained('approval_instances')->restrictOnDelete();
            $table->foreignUuid('approval_instance_step_id')->nullable()->constrained('approval_instance_steps')->restrictOnDelete();
            $table->string('type', 32); // submitted, submitted_on_behalf, assigned, rerouted, reminded, escalated, approved, rejected, skipped, cancelled, shortened, completed
            $table->uuid('actor_user_id')->nullable(); // null = system
            $table->uuid('on_behalf_of_employee_id')->nullable();
            $table->uuid('from_employee_id')->nullable();
            $table->uuid('to_employee_id')->nullable();
            $table->text('note')->nullable();
            $table->jsonb('meta')->nullable();
            $table->timestampTz('occurred_at');

            $table->index(['approval_instance_id', 'occurred_at']);
        });

        Schema::create('delegations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('delegator_employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignUuid('delegate_employee_id')->constrained('employees')->restrictOnDelete();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->text('reason')->nullable();
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('revoked_at')->nullable();
            $table->foreignUuid('revoked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['delegator_employee_id', 'starts_on', 'ends_on']);
            $table->index(['delegate_employee_id', 'starts_on', 'ends_on']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE approval_chain_steps
                ADD CONSTRAINT approval_chain_steps_kind_role CHECK ((approver_kind = 'role') = (approver_role IS NOT NULL));
            ALTER TABLE approval_instance_steps
                ADD CONSTRAINT approval_instance_steps_kind_role CHECK ((approver_kind = 'role') = (approver_role IS NOT NULL));
            ALTER TABLE delegations
                ADD CONSTRAINT delegations_not_self CHECK (delegator_employee_id <> delegate_employee_id),
                ADD CONSTRAINT delegations_dates CHECK (ends_on >= starts_on);

            CREATE INDEX approval_instance_steps_due_reminders ON approval_instance_steps (remind_at)
                WHERE status = 'pending' AND reminded_at IS NULL;
            CREATE INDEX approval_instance_steps_due_escalations ON approval_instance_steps (escalate_at)
                WHERE status = 'pending';
            CREATE INDEX approval_instance_steps_pending_employee ON approval_instance_steps (assigned_employee_id)
                WHERE status = 'pending';
            CREATE INDEX approval_instance_steps_pending_role ON approval_instance_steps (assigned_role)
                WHERE status = 'pending';

            -- The request timeline is append-only, like audit_logs.
            CREATE OR REPLACE FUNCTION hr_block_changes() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION '% is append-only: % is not allowed', TG_TABLE_NAME, TG_OP;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER approval_events_no_update_delete
                BEFORE UPDATE OR DELETE ON approval_events
                FOR EACH ROW EXECUTE FUNCTION hr_block_changes();
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('delegations');
        Schema::dropIfExists('approval_events');
        Schema::dropIfExists('approval_instance_steps');
        Schema::dropIfExists('approval_instances');
        Schema::dropIfExists('approval_chain_steps');
        Schema::dropIfExists('approval_chains');
    }
};
