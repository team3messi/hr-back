<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Security audit G-31 (re-verification, 2026-11-22): a database seeded before the seeder fix may keep an adopted system
 * letter type visible to managers. Re-assert the system flags of the coded letter types (never visible to managers,
 * never financial); the seeder does the same on every run from now on.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('document_types')
            ->whereIn('code', ['warning', 'contract_letter', 'thank_you_letter'])
            ->update(['visible_to_manager' => false, 'is_financial' => false, 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Data correction: nothing to undo.
    }
};
