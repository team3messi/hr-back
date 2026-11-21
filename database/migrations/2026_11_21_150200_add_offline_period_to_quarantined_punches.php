<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Security audit H-16 (owner, 2026-11-21): outages are common and the device pushes buffered punches late. A quarantined
// device punch records the device's last_seen_at BEFORE the push that delivered it, so HR sees the offline period
// ("offline since X → delivered at created_at") when releasing a batch. Null = the device had never pushed before.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_punches', function (Blueprint $table) {
            $table->timestampTz('quarantine_device_offline_since')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('attendance_punches', fn (Blueprint $table) => $table->dropColumn('quarantine_device_offline_since'));
    }
};
