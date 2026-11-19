<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Owner decision 2026-11-20 (reverses R10): there are no half-day leaves, only full days (+ hourly leave). */
    public function up(): void
    {
        DB::table('leave_types')->update(['allows_half_day' => false]);
    }

    public function down(): void
    {
        // Not reversible: the previous per-type values aren't known.
    }
};
