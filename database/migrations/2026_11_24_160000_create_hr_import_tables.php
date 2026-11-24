<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * HR go-live imports (owner request, 2026-11-24): employees, opening leave balances and current contracts from a
 * workbook, with the store import's two-step preview / confirm. An upload and its per-row preview; the rows' parsed
 * cell values live here only until the import is applied, expires or is pruned. Grants hr_imports.manage (HR; a
 * sensitive permission: CEO-only to add or remove).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_imports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('uploaded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('kind', 32); // employees | opening-balances | contracts
            $table->date('as_of')->nullable(); // opening balances: the date they are as of
            $table->string('file_name', 255);
            $table->string('file_path', 255)->nullable(); // private disk; null once applied, expired or pruned
            $table->unsignedBigInteger('file_size');
            $table->string('status', 20); // processing | preview_ready | applied | failed | expired
            $table->jsonb('summary')->nullable();
            $table->text('failure')->nullable();
            $table->timestampTz('preview_ready_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('applied_at')->nullable();
            $table->timestamps();
            $table->index(['uploaded_by_user_id', 'status']);
            $table->index('expires_at');
        });

        Schema::create('hr_import_rows', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('hr_import_id')->constrained('hr_imports')->cascadeOnDelete();
            $table->unsignedInteger('row'); // the Excel row number (header = 1)
            $table->string('status', 20); // ok | error | needs_choice | skipped
            $table->jsonb('data'); // parsed cell values (values only, never formulas)
            $table->jsonb('messages')->nullable();
            $table->jsonb('conflict')->nullable();
            $table->string('choice', 16)->nullable(); // skip | update
            $table->timestamps();
            $table->unique(['hr_import_id', 'row']);
        });

        $now = now();
        DB::table('permissions')->insertOrIgnore(['name' => 'hr_imports.manage', 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
        $permissionId = DB::table('permissions')->where('name', 'hr_imports.manage')->where('guard_name', 'web')->value('id');

        foreach (DB::table('roles')->where('name', 'hr')->where('guard_name', 'web')->pluck('id') as $roleId) {
            DB::table('role_has_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_import_rows');
        Schema::dropIfExists('hr_imports');
        DB::table('permissions')->where('name', 'hr_imports.manage')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
