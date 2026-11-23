<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/**
 * Training, Phase 11 group 3 (PHASE_11_PLAN.md §0.5 T1–T8): one record per training, submitted by the employee (or
 * added by HR), verified by HR. On approval the certificate is archived as an employee document of the system type
 * training_certificate (visible to the employee's head, like the training itself). Grants training.manage to HR.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trainings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $table->string('course_name', 255);
            $table->string('provider', 255);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->decimal('hours', 6, 1); // 0.5 – 500
            $table->string('status', 20)->default('under_review'); // under_review | approved | rejected | withdrawn
            $table->text('rejection_reason')->nullable();
            $table->string('certificate_path', 255)->nullable(); // private disk until approval
            $table->string('certificate_original_name', 255)->nullable();
            $table->foreignUuid('certificate_document_id')->nullable()->constrained('employee_documents')->restrictOnDelete();
            $table->foreignUuid('submitted_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('decided_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('decided_at')->nullable();
            $table->timestamps();
            $table->index(['employee_id', 'status']);
            $table->index('status');
        });

        if (! DB::table('document_types')->where('code', 'training_certificate')->exists()) {
            $columns = array_flip(DB::getSchemaBuilder()->getColumnListing('document_types'));
            $row = ['id' => (string) Str::uuid7(), 'code' => 'training_certificate', 'name_ar' => 'شهادة تدريب', 'name_en' => 'Training certificate',
                'visible_to_manager' => true, 'is_financial' => false, 'has_expiry' => false, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()];
            DB::table('document_types')->insert(array_intersect_key($row, $columns));
        }

        $now = now();
        DB::table('permissions')->insertOrIgnore(['name' => 'training.manage', 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
        $permissionId = DB::table('permissions')->where('name', 'training.manage')->where('guard_name', 'web')->value('id');
        foreach (DB::table('roles')->where('name', 'hr')->where('guard_name', 'web')->pluck('id') as $roleId) {
            DB::table('role_has_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('trainings');
    }
};
