<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** EmployeeAbsent / DayIncomplete are dispatched once per employee and date, even when the day is recomputed. */
    public function up(): void
    {
        Schema::table('attendance_days', function (Blueprint $table) {
            $table->timestampTz('absence_notified_at')->nullable()->after('computed_at');
            $table->timestampTz('incomplete_notified_at')->nullable()->after('absence_notified_at');
        });
    }

    public function down(): void
    {
        Schema::table('attendance_days', function (Blueprint $table) {
            $table->dropColumn(['absence_notified_at', 'incomplete_notified_at']);
        });
    }
};
