<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 10, F6 (owner, 2026-11-21/22): the salary is stored on the contract (history kept), in IQD only (Q3: no currency
 * column). Visible to the employee and HR only (plus the decider of an open case, M-6); written by HR, never their own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->decimal('salary', 12, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->dropColumn('salary');
        });
    }
};
