<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Security audit G-24 (re-verification, 2026-11-22): email uniqueness must ignore case, or `CEO@x` and `ceo@x` become two
 * accounts that answer the same login. Unique indexes on lower(email) for users and employees (the existing exact-match
 * indexes stay). Fails loudly if case-duplicates already exist (none in dev / test data).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE UNIQUE INDEX users_email_lower_unique ON users (lower(email)) WHERE email IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX employees_email_lower_unique ON employees (lower(email)) WHERE email IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS users_email_lower_unique');
        DB::statement('DROP INDEX IF EXISTS employees_email_lower_unique');
    }
};
