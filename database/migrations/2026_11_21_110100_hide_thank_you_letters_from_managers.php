<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Phase 9 / V10 (G3): managers see only that a thank-you letter was issued, never the archived document.
return new class extends Migration
{
    public function up(): void
    {
        DB::table('document_types')->where('code', 'thank_you_letter')->update(['visible_to_manager' => false, 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('document_types')->where('code', 'thank_you_letter')->update(['visible_to_manager' => true, 'updated_at' => now()]);
    }
};
