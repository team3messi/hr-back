<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Recruitment, Phase 11 group 3 (PHASE_11_PLAN.md §0.5 R1–R9, §6): candidates without system accounts, stages, notes,
 * a PDF CV on the private disk, conversion to an employee, and the 6-month purge of rejected candidates (Q-R1: only an
 * anonymous record stays). Grants recruitment.manage to HR.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('candidates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // Personal data: nulled by the purge (R7).
            $table->string('full_name', 255)->nullable();
            $table->string('phone', 50)->nullable();
            $table->string('email', 255)->nullable();
            $table->string('cv_path', 255)->nullable(); // private disk, PDF only
            $table->string('cv_original_name', 255)->nullable();
            $table->text('rejection_note')->nullable();
            // Kept in the anonymous record.
            $table->foreignUuid('department_id')->constrained('departments')->restrictOnDelete(); // hiring department
            $table->foreignUuid('job_title_id')->nullable()->constrained('job_titles')->restrictOnDelete();
            $table->string('source', 20); // referral | advert | other
            $table->string('stage', 20)->default('new'); // new | interview | accepted | rejected
            $table->timestampTz('stage_changed_at')->nullable();
            $table->timestampTz('interview_at')->nullable();
            $table->string('rejection_reason', 40)->nullable(); // category (R8)
            $table->foreignUuid('converted_employee_id')->nullable()->unique()->constrained('employees')->restrictOnDelete();
            $table->timestampTz('purge_after')->nullable();
            $table->timestampTz('purged_at')->nullable();
            $table->foreignUuid('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['department_id', 'stage']);
            $table->index('purge_after');
        });

        Schema::create('candidate_notes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('candidate_id')->constrained('candidates')->cascadeOnDelete();
            $table->foreignUuid('author_user_id')->constrained('users')->restrictOnDelete();
            $table->string('kind', 20); // interview | general
            $table->text('body');
            $table->timestamps();
            $table->index(['candidate_id', 'kind']);
        });

        Schema::create('candidate_stage_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('candidate_id')->constrained('candidates')->restrictOnDelete();
            $table->string('from_stage', 20)->nullable();
            $table->string('to_stage', 20);
            $table->foreignUuid('actor_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('occurred_at');
            $table->index('candidate_id');
        });

        // recruitment.manage for HR (the seeder creates it on fresh installs).
        $now = now();
        DB::table('permissions')->insertOrIgnore(['name' => 'recruitment.manage', 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
        $permissionId = DB::table('permissions')->where('name', 'recruitment.manage')->where('guard_name', 'web')->value('id');
        foreach (DB::table('roles')->where('name', 'hr')->where('guard_name', 'web')->pluck('id') as $roleId) {
            DB::table('role_has_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('candidate_stage_events');
        Schema::dropIfExists('candidate_notes');
        Schema::dropIfExists('candidates');
    }
};
