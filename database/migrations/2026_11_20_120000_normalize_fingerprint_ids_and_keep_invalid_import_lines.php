<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * - Numeric fingerprint IDs ignore leading zeros (owner decision 2026-11-20): normalise existing data.
     *   Fails loudly if two employees collapse to the same ID (HR must fix that first).
     * - Keep each import batch's invalid lines so HR can review them later.
     */
    public function up(): void
    {
        $normalize = "CASE WHEN %1\$s ~ '^[0-9]+$' THEN COALESCE(NULLIF(ltrim(%1\$s, '0'), ''), '0') ELSE trim(%1\$s) END";

        DB::statement('UPDATE employees SET fingerprint_id = '.sprintf($normalize, 'fingerprint_id').' WHERE fingerprint_id IS NOT NULL');
        DB::statement('UPDATE attendance_punches SET fingerprint_id = '.sprintf($normalize, 'fingerprint_id').' WHERE fingerprint_id IS NOT NULL');

        Schema::table('attendance_import_batches', function (Blueprint $table) {
            $table->jsonb('invalid_lines')->nullable()->after('rows_invalid');
        });
    }

    public function down(): void
    {
        Schema::table('attendance_import_batches', fn (Blueprint $table) => $table->dropColumn('invalid_lines'));
        // Normalised IDs are not restored (the original zero-padding isn't known).
    }
};
