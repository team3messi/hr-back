<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Security audit G-44 (owner, 2026-11-21): adding a FIRST email to an account that has ever logged in needs the same
 * two-person approval as a no-email reset, so the request table now holds both kinds. At most one open request of
 * either kind per account (the existing partial unique index on user_id WHERE status = 'pending').
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('password_reset_requests', function (Blueprint $table) {
            $table->string('kind', 16)->default('reset');
            $table->string('email', 255)->nullable();
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE password_reset_requests ADD CONSTRAINT password_reset_requests_kind CHECK (kind IN ('reset', 'first_email'));
            ALTER TABLE password_reset_requests ADD CONSTRAINT password_reset_requests_first_email
                CHECK (kind <> 'first_email' OR email IS NOT NULL);
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('ALTER TABLE password_reset_requests DROP CONSTRAINT IF EXISTS password_reset_requests_first_email; ALTER TABLE password_reset_requests DROP CONSTRAINT IF EXISTS password_reset_requests_kind;');
        Schema::table('password_reset_requests', fn (Blueprint $table) => $table->dropColumn(['kind', 'email']));
    }
};
