<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Phase 11: the system document type for clearance certificates (براءة ذمة) always exists (like the other coded letter
 * types, never visible to managers, not financial), so issuing a certificate never has to create it at runtime.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('document_types')->where('code', 'clearance_certificate')->exists()) {
            return;
        }
        $existing = DB::table('document_types')->where('name_ar', 'براءة ذمة')->whereNull('code')->value('id');
        if (is_string($existing)) {
            DB::table('document_types')->where('id', $existing)->update(['code' => 'clearance_certificate', 'visible_to_manager' => false, 'is_financial' => false, 'updated_at' => now()]);

            return;
        }
        $columns = array_flip(DB::getSchemaBuilder()->getColumnListing('document_types'));
        $row = ['id' => (string) Str::uuid7(), 'code' => 'clearance_certificate', 'name_ar' => 'براءة ذمة', 'name_en' => 'Clearance certificate',
            'visible_to_manager' => false, 'is_financial' => false, 'has_expiry' => false, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()];
        DB::table('document_types')->insert(array_intersect_key($row, $columns));
    }

    public function down(): void
    {
        // Reference data: kept.
    }
};
