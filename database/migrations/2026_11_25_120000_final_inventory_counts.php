<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Custody\Models\InventoryCount;
use Modules\Custody\Services\RoomCountDifferences;

/**
 * V38: a submitted inventory count is final; there is no review step. Statuses become open | completed: every
 * `submitted` and `reviewed` count is now `completed` (reviewed_by_user_id / reviewed_at stay as history). New
 * `has_differences` (counted quantity or condition differs from the records), back-filled for the completed counts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_counts', function (Blueprint $table): void {
            $table->boolean('has_differences')->default(false);
        });

        DB::table('inventory_counts')->whereIn('status', ['submitted', 'reviewed'])->update(['status' => 'completed']);

        $differences = app(RoomCountDifferences::class);

        InventoryCount::query()->where('status', 'completed')->with('lines.record')->chunkById(200, function ($counts) use ($differences): void {
            foreach ($counts as $count) {
                if ($differences->any($count)) {
                    DB::table('inventory_counts')->where('id', $count->id)->update(['has_differences' => true]);
                }
            }
        });
    }

    public function down(): void
    {
        DB::table('inventory_counts')->where('status', 'completed')->whereNotNull('reviewed_at')->update(['status' => 'reviewed']);
        DB::table('inventory_counts')->where('status', 'completed')->update(['status' => 'submitted']);

        Schema::table('inventory_counts', function (Blueprint $table): void {
            $table->dropColumn('has_differences');
        });
    }
};
