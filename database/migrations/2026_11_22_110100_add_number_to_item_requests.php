<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 10, G-36 (owner, 2026-11-22; PDF: "record … the request number"): item requests get a human-readable number
 * IR-YYYY-NNNN, sequential per year of submission (DocumentNumber kind "item_request", like HO / TL / WR). Existing rows
 * are numbered in submission order, and the counters continue from there.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('item_requests', function (Blueprint $table) {
            $table->string('number', 20)->nullable()->unique();
        });

        $counters = [];
        foreach (DB::table('item_requests')->orderBy('created_at')->orderBy('id')->get(['id', 'created_at']) as $row) {
            $year = substr((string) $row->created_at, 0, 4);
            $counters[$year] = ($counters[$year] ?? 0) + 1;
            DB::table('item_requests')->where('id', $row->id)->update(['number' => sprintf('IR-%s-%04d', $year, $counters[$year])]);
        }
        foreach ($counters as $year => $last) {
            DB::table('document_counters')->upsert(
                [['key' => "item_request:{$year}", 'last_number' => $last, 'created_at' => now(), 'updated_at' => now()]],
                ['key'], ['last_number', 'updated_at'],
            );
        }

        // NOT NULL is added by a later migration, once item-request submission assigns the number (G-36 code).
    }

    public function down(): void
    {
        Schema::table('item_requests', function (Blueprint $table) {
            $table->dropColumn('number');
        });
        DB::table('document_counters')->where('key', 'like', 'item_request:%')->delete();
    }
};
