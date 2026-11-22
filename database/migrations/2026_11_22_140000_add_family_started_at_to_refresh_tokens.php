<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Security audit G-35 (owner, 2026-11-22): a session ends `hr.auth.refresh_absolute_days` (90) after the password login
 * that started it. The start time is copied to every rotated token of the family, because old rows are pruned after 30
 * days of inactivity (MIN(created_at) would drift). Existing rows get their family's earliest created_at.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refresh_tokens', function (Blueprint $table) {
            $table->timestamp('family_started_at')->nullable();
        });

        DB::statement('UPDATE refresh_tokens r SET family_started_at = f.started
            FROM (SELECT family_id, MIN(created_at) AS started FROM refresh_tokens GROUP BY family_id) f
            WHERE r.family_id = f.family_id');
    }

    public function down(): void
    {
        Schema::table('refresh_tokens', function (Blueprint $table) {
            $table->dropColumn('family_started_at');
        });
    }
};
