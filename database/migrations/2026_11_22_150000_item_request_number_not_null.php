<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 10, G-36: now that SubmitItemRequest assigns IR-YYYY-NNNN (DocumentNumber), every item request has a number.
 * Any row still without one (created between the column and the code) is numbered first, then NOT NULL is enforced.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('item_requests')->whereNull('number')->orderBy('created_at')->orderBy('id')->get(['id', 'created_at']) as $row) {
            $year = substr((string) $row->created_at, 0, 4);
            $key = "item_request:{$year}";
            DB::table('document_counters')->insertOrIgnore(['key' => $key, 'last_number' => 0, 'created_at' => now(), 'updated_at' => now()]);
            $next = (int) DB::table('document_counters')->where('key', $key)->lockForUpdate()->value('last_number') + 1;
            DB::table('document_counters')->where('key', $key)->update(['last_number' => $next, 'updated_at' => now()]);
            DB::table('item_requests')->where('id', $row->id)->update(['number' => sprintf('IR-%s-%04d', $year, $next)]);
        }

        DB::statement('ALTER TABLE item_requests ALTER COLUMN number SET NOT NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE item_requests ALTER COLUMN number DROP NOT NULL');
    }
};
