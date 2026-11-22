<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Phase 11, group 2 (owner, 2026-11-22): custody clearance (براءة ذمة). A clearance is opened per termination (unique per
 * employee and termination date, so a rehired employee can be cleared again); its items close the former employee's
 * obligations; certificates are kept as history (a later item reopens the clearance and a new certificate supersedes the
 * old one). Nothing is ever deleted. Also grants the new clearance.manage permission to HR.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clearances', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $table->date('terminated_at');
            $table->string('status', 16)->default('open');
            $table->timestampTz('opened_at');
            $table->timestampTz('completed_at')->nullable();
            $table->foreignUuid('completed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['employee_id', 'terminated_at']);
            $table->index('status');
        });
        DB::statement("ALTER TABLE clearances ADD CONSTRAINT clearances_status CHECK (status IN ('open', 'complete', 'reopened'))");

        Schema::create('clearance_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('clearance_id')->constrained('clearances')->restrictOnDelete();
            $table->string('kind', 32);
            $table->string('title')->nullable();
            $table->string('subject_type', 64)->nullable();
            $table->uuid('subject_id')->nullable();
            $table->string('status', 16)->default('pending');
            $table->foreignUuid('resolved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('resolved_at')->nullable();
            $table->text('note')->nullable();
            $table->timestampsTz();

            $table->index(['clearance_id', 'status']);
            $table->index(['subject_type', 'subject_id']);
        });
        DB::statement("ALTER TABLE clearance_items ADD CONSTRAINT clearance_items_status CHECK (status IN ('pending', 'done', 'written_off', 'not_applicable'))");

        Schema::create('clearance_certificates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('clearance_id')->constrained('clearances')->restrictOnDelete();
            $table->foreignUuid('document_id')->constrained('employee_documents')->restrictOnDelete();
            $table->timestampTz('issued_at');
            $table->foreignUuid('issued_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->uuid('supersedes_id')->nullable()->unique();
            $table->timestampsTz();
        });

        // Self-reference added after the table exists (the primary key must be there first).
        Schema::table('clearance_certificates', function (Blueprint $table) {
            $table->foreign('supersedes_id')->references('id')->on('clearance_certificates')->restrictOnDelete();
        });

        // Records are never deleted.
        foreach (['clearances', 'clearance_items', 'clearance_certificates'] as $t) {
            DB::unprepared("CREATE TRIGGER {$t}_no_delete BEFORE DELETE ON {$t} FOR EACH ROW EXECUTE FUNCTION hr_block_changes()");
            DB::unprepared("CREATE TRIGGER {$t}_no_truncate BEFORE TRUNCATE ON {$t} FOR EACH STATEMENT EXECUTE FUNCTION hr_block_changes()");
        }

        // clearance.manage for HR (the seeder creates it on fresh installs; this covers existing databases).
        $now = now();
        DB::table('permissions')->insertOrIgnore(['name' => 'clearance.manage', 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
        $roleId = DB::table('roles')->where('name', 'hr')->where('guard_name', 'web')->value('id');
        $permissionId = DB::table('permissions')->where('name', 'clearance.manage')->where('guard_name', 'web')->value('id');
        if ($roleId !== null && $permissionId !== null) {
            DB::table('role_has_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        foreach (['clearance_certificates', 'clearance_items', 'clearances'] as $t) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$t}_no_delete ON {$t}; DROP TRIGGER IF EXISTS {$t}_no_truncate ON {$t};");
            Schema::dropIfExists($t);
        }
    }
};
