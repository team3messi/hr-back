<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * V26: a default permission the CEO or the system admin removed from a role in the app is recorded here, so
 * `identity:sync-role-defaults` never re-adds it. A later re-grant through the app deletes the record.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('role_permission_removals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('role_name', 125);
            $table->string('permission_name', 125);
            $table->foreignUuid('removed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('removed_at');
            $table->timestamps();
            $table->unique(['role_name', 'permission_name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('role_permission_removals');
    }
};
