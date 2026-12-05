<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** V51 (owner): hourly leave may start and end at ANY minute (it was on 15-minute steps, E11). */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('leave_types')->where('code', 'hourly')->where('step_minutes', 15)->update(['step_minutes' => 1, 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('leave_types')->where('code', 'hourly')->where('step_minutes', 1)->update(['step_minutes' => 15, 'updated_at' => now()]);
    }
};
