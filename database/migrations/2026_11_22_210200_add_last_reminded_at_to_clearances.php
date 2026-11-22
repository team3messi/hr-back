<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 11: clearance:remind is idempotent: it reminds when N working days passed since (last_reminded_at ?? opened_at). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clearances', function (Blueprint $table) {
            $table->timestampTz('last_reminded_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('clearances', function (Blueprint $table) {
            $table->dropColumn('last_reminded_at');
        });
    }
};
