<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rooms (R5 / R6): a room count may record one custody record in several condition parts (e.g. 3 used + 1 damaged),
 * so a record may have more than one line in a count.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_count_lines', function (Blueprint $table) {
            $table->dropUnique(['inventory_count_id', 'custody_record_id']);
            $table->index(['inventory_count_id', 'custody_record_id']);
        });
    }

    public function down(): void
    {
        Schema::table('inventory_count_lines', function (Blueprint $table) {
            $table->dropIndex(['inventory_count_id', 'custody_record_id']);
            $table->unique(['inventory_count_id', 'custody_record_id']);
        });
    }
};
