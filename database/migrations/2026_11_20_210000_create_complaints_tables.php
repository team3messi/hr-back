<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 5: complaints (docs/PHASE_5_PLAN.md). Content columns marked "encrypted" hold Laravel-encrypted text (APP_KEY),
 * so database access alone can't read them. Nothing here can ever be deleted; history tables are append-only.
 */
return new class extends Migration
{
    public function up(): void
    {
        // "Admin/HR staff" includes members of departments flagged here (forces very confidential).
        Schema::table('departments', function (Blueprint $table) {
            $table->boolean('is_admin_hr')->default(false);
        });

        Schema::create('complaints', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('number', 32)->unique(); // CMP-2026-0007, gapless per year (document_counters)
            $table->foreignUuid('complainant_employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignUuid('submitted_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('routing_department_id')->constrained('departments')->restrictOnDelete(); // frozen at filing
            $table->uuid('related_complaint_id')->nullable(); // CP3 (FK added below: self-reference)
            $table->text('subject');      // encrypted
            $table->text('description');  // encrypted
            $table->string('level', 24);          // normal | confidential | very_confidential | owner
            $table->string('minimum_level', 24);  // forced by the accused; never lowered
            $table->string('channel', 24);        // department_manager | administration | ceo | owner
            $table->string('status', 16);         // open | in_progress | closed
            $table->foreignUuid('handler_user_id')->nullable()->constrained('users')->restrictOnDelete(); // null = whole pool
            $table->timestampTz('submitted_at');
            $table->timestampTz('due_at');
            $table->timestampTz('escalated_at')->nullable();
            $table->foreignUuid('escalated_to_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('reminded_at')->nullable();
            $table->timestampTz('closed_at')->nullable();
            $table->foreignUuid('closed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('closing_note')->nullable(); // encrypted
            $table->timestamps();

            $table->index(['channel', 'status']);
            $table->index('complainant_employee_id');
            $table->index('handler_user_id');
            $table->index(['status', 'due_at']);
        });

        Schema::table('complaints', function (Blueprint $table) {
            $table->foreign('related_complaint_id')->references('id')->on('complaints')->restrictOnDelete();
        });

        Schema::create('complaint_parties', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('complaint_id')->constrained('complaints')->restrictOnDelete();
            $table->string('party_type', 16); // employee | department
            $table->foreignUuid('employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->foreignUuid('department_id')->nullable()->constrained('departments')->restrictOnDelete();
            $table->string('forced_level', 24); // normal | confidential | very_confidential | owner (snapshot)
            $table->string('forced_reason', 48); // none | complainants_manager | complainants_department | administration_hr_staff | administration_hr_department | deputy_ceo | ceo
            $table->timestampTz('created_at');

            $table->index('complaint_id');
            $table->index('employee_id');
            $table->index('department_id');
        });

        // Disclosure after closing (any level, the handler's choice): the disclosed people see status + closing note only.
        Schema::create('complaint_disclosures', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('complaint_id')->constrained('complaints')->restrictOnDelete();
            $table->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignUuid('disclosed_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('disclosed_at');

            $table->unique(['complaint_id', 'employee_id']);
            $table->index('employee_id');
        });

        Schema::create('complaint_level_changes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('complaint_id')->constrained('complaints')->restrictOnDelete();
            $table->string('from_level', 24)->nullable();
            $table->string('to_level', 24);
            $table->string('from_channel', 24)->nullable();
            $table->string('to_channel', 24);
            $table->foreignUuid('actor_user_id')->nullable()->constrained('users')->restrictOnDelete(); // null = system
            $table->string('reason', 32); // filed | raised | forwarded | escalated
            $table->timestampTz('occurred_at');

            $table->index('complaint_id');
        });

        Schema::create('complaint_assignments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('complaint_id')->constrained('complaints')->restrictOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('assigned_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('kind', 16); // taken | assigned | escalation
            $table->timestampTz('started_at');
            $table->timestampTz('ended_at')->nullable();

            $table->index('complaint_id');
        });

        Schema::create('complaint_messages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('complaint_id')->constrained('complaints')->restrictOnDelete();
            $table->foreignUuid('author_user_id')->constrained('users')->restrictOnDelete();
            $table->string('audience', 32); // shared (complainant + handlers) | internal (handlers only)
            $table->text('body'); // encrypted
            $table->timestampTz('created_at');

            $table->index('complaint_id');
        });

        Schema::create('complaint_attachments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('complaint_id')->constrained('complaints')->restrictOnDelete();
            $table->foreignUuid('message_id')->nullable()->constrained('complaint_messages')->restrictOnDelete();
            $table->foreignUuid('uploaded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('audience', 32); // shared (complainant + handlers) | internal (handlers only)
            $table->text('original_name'); // encrypted
            $table->string('path', 512);   // file contents encrypted on disk
            $table->string('mime_type', 128);
            $table->unsignedBigInteger('size');
            $table->timestampTz('created_at');

            $table->index('complaint_id');
        });

        // §13.2-7: every authorized access, kept OUT of audit_logs. Metadata only, never content.
        Schema::create('complaint_access_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('complaint_id')->constrained('complaints')->restrictOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->restrictOnDelete(); // null = system
            $table->string('action', 32);
            $table->jsonb('meta')->nullable(); // metadata only, never content
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestampTz('occurred_at');

            $table->index(['complaint_id', 'occurred_at']);
            $table->index('user_id');
        });

        // §13.2-4 / §13.2-8: recorded by the CEO (ceo channel) or the owner (owner channel) personally.
        Schema::create('complaint_delegations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('channel', 16); // ceo | owner
            $table->foreignUuid('delegator_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('delegate_user_id')->constrained('users')->restrictOnDelete();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->text('reason')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->foreignUuid('revoked_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['delegate_user_id', 'starts_on', 'ends_on']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE complaints
                ADD CONSTRAINT complaints_level_values CHECK (level IN ('normal', 'confidential', 'very_confidential', 'owner')
                    AND minimum_level IN ('normal', 'confidential', 'very_confidential', 'owner')),
                ADD CONSTRAINT complaints_channel_values CHECK (channel IN ('department_manager', 'administration', 'ceo', 'owner')),
                ADD CONSTRAINT complaints_status_values CHECK (status IN ('open', 'in_progress', 'closed'));
            ALTER TABLE complaint_parties ADD CONSTRAINT complaint_parties_target CHECK (
                (party_type = 'employee' AND employee_id IS NOT NULL AND department_id IS NULL)
                OR (party_type = 'department' AND department_id IS NOT NULL AND employee_id IS NULL)
            );
            ALTER TABLE complaint_messages ADD CONSTRAINT complaint_messages_audience CHECK (audience IN ('shared', 'internal'));
            ALTER TABLE complaint_attachments ADD CONSTRAINT complaint_attachments_audience CHECK (audience IN ('shared', 'internal'));
            ALTER TABLE complaint_parties ADD CONSTRAINT complaint_parties_forced_level CHECK (forced_level IN ('normal', 'confidential', 'very_confidential', 'owner'));

            -- Assignments: only ended_at may be set (once).
            CREATE OR REPLACE FUNCTION hr_complaint_assignments_guard() RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'complaint_assignments can not be deleted';
                END IF;
                IF OLD.ended_at IS NOT NULL OR NEW.complaint_id <> OLD.complaint_id OR NEW.user_id <> OLD.user_id
                    OR NEW.assigned_by_user_id IS DISTINCT FROM OLD.assigned_by_user_id OR NEW.kind <> OLD.kind
                    OR NEW.started_at <> OLD.started_at THEN
                    RAISE EXCEPTION 'complaint_assignments: only ended_at may be set, once';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER complaint_assignments_guard BEFORE UPDATE OR DELETE ON complaint_assignments FOR EACH ROW EXECUTE FUNCTION hr_complaint_assignments_guard();
            ALTER TABLE complaint_delegations
                ADD CONSTRAINT complaint_delegations_channel CHECK (channel IN ('ceo', 'owner')),
                ADD CONSTRAINT complaint_delegations_dates CHECK (ends_on >= starts_on),
                ADD CONSTRAINT complaint_delegations_not_self CHECK (delegator_user_id <> delegate_user_id);

            CREATE OR REPLACE FUNCTION hr_level_rank(level text) RETURNS int AS $$
                SELECT CASE level WHEN 'normal' THEN 0 WHEN 'confidential' THEN 1 WHEN 'very_confidential' THEN 2 WHEN 'owner' THEN 3 END
            $$ LANGUAGE sql IMMUTABLE;

            -- Complaints are never deleted; the level never drops below the forced minimum or the previous level;
            -- a closed complaint is frozen (CP3: no reopening).
            CREATE OR REPLACE FUNCTION hr_complaints_guard() RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    IF hr_level_rank(NEW.level) < hr_level_rank(NEW.minimum_level) THEN
                        RAISE EXCEPTION 'complaints: level below the forced minimum';
                    END IF;
                    RETURN NEW;
                END IF;
                IF OLD.status = 'closed' THEN
                    RAISE EXCEPTION 'complaints: a closed complaint can not be changed';
                END IF;
                IF hr_level_rank(NEW.level) < hr_level_rank(OLD.level)
                    OR hr_level_rank(NEW.minimum_level) < hr_level_rank(OLD.minimum_level)
                    OR hr_level_rank(NEW.level) < hr_level_rank(NEW.minimum_level) THEN
                    RAISE EXCEPTION 'complaints: the level can only be raised';
                END IF;
                IF NEW.number <> OLD.number OR NEW.complainant_employee_id <> OLD.complainant_employee_id
                    OR NEW.submitted_by_user_id <> OLD.submitted_by_user_id OR NEW.submitted_at <> OLD.submitted_at
                    OR NEW.subject <> OLD.subject OR NEW.description <> OLD.description THEN
                    RAISE EXCEPTION 'complaints: filed content can not be changed';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER complaints_guard BEFORE INSERT OR UPDATE ON complaints FOR EACH ROW EXECUTE FUNCTION hr_complaints_guard();

            CREATE OR REPLACE FUNCTION hr_block_changes() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION '% is append-only: % is not allowed', TG_TABLE_NAME, TG_OP;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER complaints_no_delete BEFORE DELETE ON complaints FOR EACH ROW EXECUTE FUNCTION hr_block_changes();
            CREATE TRIGGER complaint_delegations_no_delete BEFORE DELETE ON complaint_delegations FOR EACH ROW EXECUTE FUNCTION hr_block_changes();
        SQL);

        foreach (['complaint_parties', 'complaint_disclosures', 'complaint_level_changes',
            'complaint_messages', 'complaint_attachments', 'complaint_access_logs'] as $table) {
            DB::unprepared("CREATE TRIGGER {$table}_append_only BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION hr_block_changes();");
        }

        foreach (['complaints', 'complaint_parties', 'complaint_disclosures', 'complaint_level_changes', 'complaint_assignments',
            'complaint_messages', 'complaint_attachments', 'complaint_access_logs', 'complaint_delegations'] as $table) {
            DB::unprepared("CREATE TRIGGER {$table}_no_truncate BEFORE TRUNCATE ON {$table} FOR EACH STATEMENT EXECUTE FUNCTION hr_block_changes();");
        }
    }

    public function down(): void
    {
        foreach (['complaint_delegations', 'complaint_access_logs', 'complaint_attachments', 'complaint_messages',
            'complaint_assignments', 'complaint_level_changes', 'complaint_disclosures', 'complaint_parties', 'complaints'] as $table) {
            Schema::dropIfExists($table);
        }
        DB::unprepared('DROP FUNCTION IF EXISTS hr_complaints_guard(); DROP FUNCTION IF EXISTS hr_complaint_assignments_guard(); DROP FUNCTION IF EXISTS hr_level_rank(text);');
        Schema::table('departments', fn (Blueprint $table) => $table->dropColumn('is_admin_hr'));
    }
};
