<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * V29: move open approval steps held by the CEO / Deputy CEO, or by a manager outside the requester's own department,
 * to where V29 routes them (own manager, else HR; the Deputy only as the HR-own fallback). Idempotent; a fresh
 * database has no open steps.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('approval_instance_steps')->exists()) {
            Artisan::call('workflow:reroute-v29');
        }
    }

    public function down(): void
    {
        // Rerouted steps stay where they are (re-assigning back to the CEO / Deputy is never wanted).
    }
};
