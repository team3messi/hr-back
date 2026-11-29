<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * V44 / V45: only HR and the storekeeper conduct inventory counts, and the department head is the only person in
 * charge of a department's custody. The department custody follower (one per department) and a room's own
 * responsible are removed: the table and the column are dropped, the clearance items that tracked a follower are
 * deleted, and `inventory.conduct` goes to the storekeeper role as well.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('clearance_items')->where('kind', 'custody_follower')->delete();

        Schema::dropIfExists('department_custody_followers');

        if (Schema::hasColumn('rooms', 'responsible_employee_id')) {
            Schema::table('rooms', function (Blueprint $table): void {
                $table->dropColumn('responsible_employee_id'); // its index and foreign key go with it
            });
        }

        DB::table('permissions')->insertOrIgnore(['name' => 'inventory.conduct', 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
        $permissionId = DB::table('permissions')->where('name', 'inventory.conduct')->where('guard_name', 'web')->value('id');

        foreach (DB::table('roles')->where('name', 'storekeeper')->where('guard_name', 'web')->pluck('id') as $roleId) {
            DB::table('role_has_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::create('department_custody_followers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('department_id')->unique()->constrained('departments')->restrictOnDelete();
            $table->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignUuid('appointed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('appointed_at');
            $table->timestamps();
        });

        Schema::table('rooms', function (Blueprint $table): void {
            $table->foreignUuid('responsible_employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->index('responsible_employee_id');
        });
    }
};
