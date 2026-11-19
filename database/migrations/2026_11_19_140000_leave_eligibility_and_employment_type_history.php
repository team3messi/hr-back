<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Interns / trainees (owner decisions 2026-11-19):
     * - leave-type eligibility is explicit per employment type (HR-editable): `is_eligible` on the per-type rules
     *   table; `amount` becomes nullable because types without a balance (unpaid, maternity) have no amount;
     * - the employment type is part of the dated job history, so accrual uses the type in effect each month
     *   (an intern converted in July keeps Jan–Jun as trainee).
     */
    public function up(): void
    {
        Schema::table('leave_entitlement_defaults', function (Blueprint $table) {
            $table->boolean('is_eligible')->default(true)->after('employment_type');
            $table->decimal('amount', 8, 2)->nullable()->change();
        });

        Schema::table('employee_job_history', function (Blueprint $table) {
            $table->string('employment_type', 32)->nullable()->after('job_title_id');
        });

        // Backfill every history row with the employee's current employment type.
        DB::statement(<<<'SQL'
            UPDATE employee_job_history h
               SET employment_type = e.employment_type
              FROM employees e
             WHERE e.id = h.employee_id
        SQL);

        Schema::table('employee_job_history', function (Blueprint $table) {
            $table->string('employment_type', 32)->nullable(false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('employee_job_history', fn (Blueprint $table) => $table->dropColumn('employment_type'));

        DB::table('leave_entitlement_defaults')->whereNull('amount')->delete();

        Schema::table('leave_entitlement_defaults', function (Blueprint $table) {
            $table->dropColumn('is_eligible');
            $table->decimal('amount', 8, 2)->nullable(false)->change();
        });
    }
};
