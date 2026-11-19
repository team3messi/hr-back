<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Review fixes (Phase 4):
 * - a write-off decided on a DAMAGED return links to that return, so the quantity is not subtracted from the
 *   holder's open custody twice (once as returned, once as written off);
 * - at most one open inventory count per department (database backstop for the count job).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('custody_write_offs', function (Blueprint $table) {
            $table->foreignUuid('custody_return_id')->nullable()->unique()->after('custody_record_id')
                ->constrained('custody_returns')->restrictOnDelete();
        });

        DB::statement("CREATE UNIQUE INDEX inventory_counts_one_open_per_department ON inventory_counts (department_id) WHERE status = 'open'");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS inventory_counts_one_open_per_department');

        Schema::table('custody_write_offs', fn (Blueprint $table) => $table->dropConstrainedForeignId('custody_return_id'));
    }
};
