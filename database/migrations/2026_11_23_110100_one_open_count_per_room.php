<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Rooms (R7): a department schedule opens one count per room, so "one open count per department" becomes "one open
 * room-less count per department" plus "one open count per room".
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('DROP INDEX IF EXISTS inventory_counts_one_open_per_department');
        DB::statement("CREATE UNIQUE INDEX inventory_counts_one_open_per_department ON inventory_counts (department_id) WHERE status = 'open' AND room_id IS NULL");
        DB::statement("CREATE UNIQUE INDEX inventory_counts_one_open_per_room ON inventory_counts (room_id) WHERE status = 'open' AND room_id IS NOT NULL");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS inventory_counts_one_open_per_room');
        DB::statement('DROP INDEX IF EXISTS inventory_counts_one_open_per_department');
        DB::statement("CREATE UNIQUE INDEX inventory_counts_one_open_per_department ON inventory_counts (department_id) WHERE status = 'open'");
    }
};
