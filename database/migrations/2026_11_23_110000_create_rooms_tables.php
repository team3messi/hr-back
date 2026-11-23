<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rooms and room inventory (docs/ROOMS_PLAN.md, owner 2026-11-23): a room is a place for department custody. Additive:
 * existing department custody keeps room_id null ("no room yet") until moved; personal custody is unchanged.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rooms', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('department_id')->constrained('departments')->restrictOnDelete();
            $table->string('name_ar', 150);
            $table->string('name_en', 150)->nullable();
            $table->string('code', 32)->nullable()->unique();
            $table->boolean('general')->default(false); // meeting room, kitchen, reception (HR's department)
            // R2: null = the department's custody follower (default the head); required for general rooms.
            $table->foreignUuid('responsible_employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index('department_id');
            $table->index('responsible_employee_id');
        });

        Schema::table('custody_records', function (Blueprint $table) {
            $table->foreignUuid('room_id')->nullable()->constrained('rooms')->restrictOnDelete();
            $table->string('condition', 16)->nullable(); // new | used | damaged (room custody)
            $table->string('serial', 100)->nullable();   // free text (registered items)
            $table->text('notes')->nullable();
            $table->index('room_id');
        });

        Schema::table('handovers', function (Blueprint $table) {
            $table->string('kind', 20)->default('store'); // store | registration (R4: no stock movement)
            $table->foreignUuid('room_id')->nullable()->constrained('rooms')->restrictOnDelete();
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->foreignUuid('room_id')->nullable()->constrained('rooms')->nullOnDelete();
        });

        Schema::table('inventory_counts', function (Blueprint $table) {
            $table->foreignUuid('room_id')->nullable()->constrained('rooms')->restrictOnDelete();
            $table->foreignUuid('signed_by_employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->timestampTz('signed_at')->nullable();
            $table->index('room_id');
        });

        Schema::table('inventory_count_schedules', function (Blueprint $table) {
            $table->foreignUuid('room_id')->nullable()->constrained('rooms')->restrictOnDelete();
        });
        // inventory_count_lines.condition is string(16): it already takes new / used / damaged (no change needed).
    }

    public function down(): void
    {
        Schema::table('inventory_count_schedules', fn (Blueprint $table) => $table->dropConstrainedForeignId('room_id'));
        Schema::table('inventory_counts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('room_id');
            $table->dropConstrainedForeignId('signed_by_employee_id');
            $table->dropColumn('signed_at');
        });
        Schema::table('employees', fn (Blueprint $table) => $table->dropConstrainedForeignId('room_id'));
        Schema::table('handovers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('room_id');
            $table->dropColumn('kind');
        });
        Schema::table('custody_records', function (Blueprint $table) {
            $table->dropConstrainedForeignId('room_id');
            $table->dropColumn(['condition', 'serial', 'notes']);
        });
        Schema::dropIfExists('rooms');
    }
};
