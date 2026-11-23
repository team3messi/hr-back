<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Store workbook import (docs/STORE_IMPORT_PLAN.md, owner 2026-11-23): an upload, its per-row preview, and the
 * disputes of custody imported in someone's name. Handovers and stock movements record the import they came from.
 * Grants store.import (storekeeper + HR) and custody.import_disputes.decide (HR).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_imports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('uploaded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('file_name', 255);
            $table->string('file_path', 255)->nullable(); // private disk; null once applied, expired or pruned
            $table->unsignedBigInteger('file_size');
            $table->boolean('update_details')->default(false);
            $table->string('status', 20); // processing | preview_ready | applied | failed | expired
            $table->jsonb('summary')->nullable(); // per-sheet counts
            $table->text('failure')->nullable();
            $table->timestampTz('preview_ready_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('applied_at')->nullable();
            $table->timestamps();
            $table->index(['uploaded_by_user_id', 'status']);
            $table->index('expires_at');
        });

        Schema::create('store_import_rows', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('store_import_id')->constrained('store_imports')->cascadeOnDelete();
            $table->string('sheet', 20); // items | handovers
            $table->unsignedInteger('row'); // Excel row number (header = 1)
            $table->string('status', 20); // ok | skipped | error | warning | needs_choice
            $table->jsonb('data'); // parsed cell values
            $table->jsonb('messages')->nullable();
            $table->jsonb('candidates')->nullable();
            $table->jsonb('choice')->nullable();
            $table->timestamps();
            $table->unique(['store_import_id', 'sheet', 'row']);
        });

        Schema::table('handovers', function (Blueprint $table) {
            $table->foreignUuid('store_import_id')->nullable()->constrained('store_imports')->restrictOnDelete();
            $table->boolean('acknowledged_on_paper')->default(false);
            $table->index('store_import_id');
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->foreignUuid('store_import_id')->nullable()->constrained('store_imports')->restrictOnDelete();
            $table->date('occurred_on')->nullable(); // the file's date for imported movements (recorded on the import day)
        });

        Schema::create('custody_import_disputes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('store_import_id')->constrained('store_imports')->restrictOnDelete();
            $table->foreignUuid('submitted_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('employee_id')->nullable()->constrained('employees')->restrictOnDelete(); // the holder
            $table->foreignUuid('department_id')->nullable()->constrained('departments')->restrictOnDelete(); // department custody
            $table->text('reason');
            $table->string('status', 20)->default('pending'); // pending | rejected | upheld
            $table->foreignUuid('decided_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });

        Schema::create('custody_import_dispute_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('dispute_id')->constrained('custody_import_disputes')->cascadeOnDelete();
            $table->foreignUuid('custody_record_id')->constrained('custody_records')->restrictOnDelete();
            $table->string('action', 20)->nullable(); // close | transfer (when upheld)
            $table->timestamps();
            $table->unique(['dispute_id', 'custody_record_id']);
        });

        // New permissions for existing databases (the seeder creates them on fresh installs).
        $now = now();
        $grants = ['store.import' => ['storekeeper', 'hr'], 'custody.import_disputes.decide' => ['hr']];
        foreach ($grants as $name => $roles) {
            DB::table('permissions')->insertOrIgnore(['name' => $name, 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
            $permissionId = DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->value('id');
            foreach (DB::table('roles')->whereIn('name', $roles)->where('guard_name', 'web')->pluck('id') as $roleId) {
                DB::table('role_has_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('custody_import_dispute_lines');
        Schema::dropIfExists('custody_import_disputes');
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('store_import_id');
            $table->dropColumn('occurred_on');
        });
        Schema::table('handovers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('store_import_id');
            $table->dropColumn('acknowledged_on_paper');
        });
        Schema::dropIfExists('store_import_rows');
        Schema::dropIfExists('store_imports');
    }
};
