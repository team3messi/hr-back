<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Incoming and outgoing correspondence (الصادر والوارد), Phase 11 group 3 (PHASE_11_PLAN.md §0.5 CO1–CO7, §8, C4).
 * Numbers come from DocumentNumber (IN-YYYY-NNNN / OUT-YYYY-NNNN, gapless per year and direction; no own counter,
 * CLAUDE.md A.18). Records are never deleted. Grants correspondence.manage to HR.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('correspondence', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('direction', 10); // incoming | outgoing
            $table->string('number', 32)->unique(); // IN-2026-0001 / OUT-2026-0001
            $table->unsignedSmallInteger('year'); // the registration year (the number's year)
            $table->string('external_reference', 100)->nullable(); // the sender's own number
            $table->date('letter_date');
            $table->date('registered_on');
            $table->string('counterparty', 255); // sender (incoming) or recipient (outgoing)
            $table->string('subject', 500);
            $table->text('summary')->nullable();
            $table->boolean('is_confidential')->default(false);
            $table->string('status', 20)->default('registered'); // registered | assigned | in_progress | closed
            $table->date('due_on')->nullable();
            $table->uuid('in_reply_to_id')->nullable();
            $table->timestampTz('closed_at')->nullable();
            $table->timestampTz('last_due_reminder_at')->nullable();
            $table->timestampTz('last_overdue_notice_at')->nullable();
            $table->foreignUuid('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['direction', 'year']);
            $table->index(['status', 'due_on']);
            $table->index('is_confidential');
        });
        Schema::table('correspondence', function (Blueprint $table) {
            $table->foreign('in_reply_to_id')->references('id')->on('correspondence')->restrictOnDelete();
        });

        Schema::create('correspondence_assignees', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('correspondence_id')->constrained('correspondence')->restrictOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('assigned_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('assigned_at');
            $table->foreignUuid('removed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('removed_at')->nullable(); // access ends at once; the row stays as history
            $table->timestamps();
            $table->index(['correspondence_id', 'removed_at']);
            $table->index(['user_id', 'removed_at']);
        });
        // One active assignment per person and letter.
        DB::statement('CREATE UNIQUE INDEX correspondence_assignees_one_active ON correspondence_assignees (correspondence_id, user_id) WHERE removed_at IS NULL');

        Schema::create('correspondence_concerns', function (Blueprint $table) { // C4: these people never see the letter
            $table->uuid('id')->primary();
            $table->foreignUuid('correspondence_id')->constrained('correspondence')->restrictOnDelete();
            $table->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['correspondence_id', 'employee_id']);
            $table->index('employee_id');
        });

        Schema::create('correspondence_comments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('correspondence_id')->constrained('correspondence')->restrictOnDelete();
            $table->foreignUuid('author_user_id')->constrained('users')->restrictOnDelete();
            $table->text('body');
            $table->timestamps();
            $table->index('correspondence_id');
        });

        Schema::create('correspondence_attachments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('correspondence_id')->constrained('correspondence')->restrictOnDelete();
            $table->foreignUuid('uploaded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('path', 255); // private disk
            $table->string('original_name', 255);
            $table->string('mime', 100);
            $table->unsignedBigInteger('size');
            $table->timestamps();
            $table->index('correspondence_id');
        });

        Schema::create('correspondence_status_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('correspondence_id')->constrained('correspondence')->restrictOnDelete();
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->foreignUuid('actor_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('occurred_at');
            $table->index('correspondence_id');
        });

        // Records are never deleted (CO3).
        foreach (['correspondence', 'correspondence_assignees', 'correspondence_concerns', 'correspondence_comments',
            'correspondence_attachments', 'correspondence_status_events'] as $t) {
            DB::unprepared("CREATE TRIGGER {$t}_no_delete BEFORE DELETE ON {$t} FOR EACH ROW EXECUTE FUNCTION hr_block_changes()");
            DB::unprepared("CREATE TRIGGER {$t}_no_truncate BEFORE TRUNCATE ON {$t} FOR EACH STATEMENT EXECUTE FUNCTION hr_block_changes()");
        }

        // correspondence.manage for HR (the seeder creates it on fresh installs).
        $now = now();
        DB::table('permissions')->insertOrIgnore(['name' => 'correspondence.manage', 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
        $permissionId = DB::table('permissions')->where('name', 'correspondence.manage')->where('guard_name', 'web')->value('id');
        foreach (DB::table('roles')->where('name', 'hr')->where('guard_name', 'web')->pluck('id') as $roleId) {
            DB::table('role_has_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        foreach (['correspondence_status_events', 'correspondence_attachments', 'correspondence_comments',
            'correspondence_concerns', 'correspondence_assignees', 'correspondence'] as $t) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$t}_no_delete ON {$t}");
            DB::unprepared("DROP TRIGGER IF EXISTS {$t}_no_truncate ON {$t}");
        }
        Schema::dropIfExists('correspondence_status_events');
        Schema::dropIfExists('correspondence_attachments');
        Schema::dropIfExists('correspondence_comments');
        Schema::dropIfExists('correspondence_concerns');
        Schema::dropIfExists('correspondence_assignees');
        Schema::table('correspondence', fn (Blueprint $table) => $table->dropForeign(['in_reply_to_id']));
        Schema::dropIfExists('correspondence');
    }
};
