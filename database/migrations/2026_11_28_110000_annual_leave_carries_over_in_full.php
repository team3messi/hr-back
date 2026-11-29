<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * V48 (client decision): every unused annual-leave day (even one or two) carries into 1 January of the next
     * year; nothing is forfeited. 366 is the largest cap the leave type form accepts, so it never bites. Only the
     * old default (10) is replaced: a cap HR changed on purpose is left alone.
     */
    public function up(): void
    {
        DB::table('leave_types')->where('code', 'annual')->where('carry_over_max', 10)->update(['carry_over_max' => 366]);
    }

    public function down(): void
    {
        DB::table('leave_types')->where('code', 'annual')->where('carry_over_max', 366)->update(['carry_over_max' => 10]);
    }
};
