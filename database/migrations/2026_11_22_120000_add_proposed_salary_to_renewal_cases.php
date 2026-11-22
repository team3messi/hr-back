<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 10, M-6 (owner, 2026-11-22): HR's renewal recommendation carries a structured proposed salary (IQD), so no figure
 * is ever written in free-text notes. Protected like salary: visible to HR and the case's decider only (while the case
 * awaits their decision), absent from lists and exports, [hidden] in audit values for the system admin.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contract_renewal_cases', function (Blueprint $table) {
            $table->decimal('proposed_salary', 12, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('contract_renewal_cases', function (Blueprint $table) {
            $table->dropColumn('proposed_salary');
        });
    }
};
