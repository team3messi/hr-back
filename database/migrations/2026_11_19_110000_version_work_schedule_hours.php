<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Schedule hours are versioned by date (owner decision 2026-11-19): editing a schedule's hours creates a
     * new version with an effective date, so past dates keep the hours that applied then (needed for
     * attendance calculation). Days now belong to a version instead of directly to the schedule.
     */
    public function up(): void
    {
        Schema::create('work_schedule_versions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('work_schedule_id')->constrained('work_schedules')->cascadeOnDelete();
            $table->date('effective_from');
            $table->timestamps();

            $table->unique(['work_schedule_id', 'effective_from']);
        });

        Schema::table('work_schedule_days', function (Blueprint $table) {
            $table->uuid('work_schedule_version_id')->nullable()->after('id');
        });

        // Existing schedules: one initial version effective from the schedule's creation date.
        foreach (DB::table('work_schedules')->get(['id', 'created_at']) as $schedule) {
            $versionId = (string) Str::uuid7();
            DB::table('work_schedule_versions')->insert([
                'id' => $versionId,
                'work_schedule_id' => $schedule->id,
                'effective_from' => substr((string) ($schedule->created_at ?? now()), 0, 10),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('work_schedule_days')->where('work_schedule_id', $schedule->id)
                ->update(['work_schedule_version_id' => $versionId]);
        }

        Schema::table('work_schedule_days', function (Blueprint $table) {
            $table->dropUnique(['work_schedule_id', 'weekday']);
            $table->dropForeign(['work_schedule_id']);
            $table->dropColumn('work_schedule_id');
        });

        Schema::table('work_schedule_days', function (Blueprint $table) {
            $table->uuid('work_schedule_version_id')->nullable(false)->change();
            $table->foreign('work_schedule_version_id')->references('id')->on('work_schedule_versions')->cascadeOnDelete();
            $table->unique(['work_schedule_version_id', 'weekday']);
        });
    }

    public function down(): void
    {
        Schema::table('work_schedule_days', function (Blueprint $table) {
            $table->uuid('work_schedule_id')->nullable()->after('id');
        });

        // Keep only the latest version's days (history is lost when rolling back).
        foreach (DB::table('work_schedule_versions')->orderBy('effective_from')->get() as $version) {
            DB::table('work_schedule_days')->where('work_schedule_version_id', $version->id)
                ->update(['work_schedule_id' => $version->work_schedule_id]);
        }
        DB::table('work_schedule_days')->whereIn('work_schedule_version_id', function ($q) {
            $q->select('v.id')->from('work_schedule_versions as v')
                ->whereRaw('v.effective_from < (select max(v2.effective_from) from work_schedule_versions v2 where v2.work_schedule_id = v.work_schedule_id)');
        })->delete();

        Schema::table('work_schedule_days', function (Blueprint $table) {
            $table->dropUnique(['work_schedule_version_id', 'weekday']);
            $table->dropForeign(['work_schedule_version_id']);
            $table->dropColumn('work_schedule_version_id');
        });
        Schema::table('work_schedule_days', function (Blueprint $table) {
            $table->uuid('work_schedule_id')->nullable(false)->change();
            $table->foreign('work_schedule_id')->references('id')->on('work_schedules')->cascadeOnDelete();
            $table->unique(['work_schedule_id', 'weekday']);
        });

        Schema::dropIfExists('work_schedule_versions');
    }
};
