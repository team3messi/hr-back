<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * V36 (client, 2026-11-25): no forced password change at first sign-in. Every account works at once with the password
 * it was given; the column stays (the API's `must_change_password` is deprecated and always false) and now defaults to
 * false. Not reversible in data: the old flags are not restored.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->where('must_change_password', true)->update(['must_change_password' => false]);

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('must_change_password')->default(false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('must_change_password')->default(true)->change();
        });
    }
};
