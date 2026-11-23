<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * V26: bring existing databases up to the code's default role permissions once (later deploys run
 * `identity:sync-role-defaults` themselves). A fresh database has no roles yet: the seeder applies the defaults.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('roles')->exists()) {
            Artisan::call('identity:sync-role-defaults');
        }
    }

    public function down(): void
    {
        // Additions are kept (the sync never removes; a rollback must not strip permissions).
    }
};
