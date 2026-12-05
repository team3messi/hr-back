<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * V55: besides the monthly form, an employee may have weekly forms and forms for days the evaluator chooses. A form
 * stays attached to the cycle of the month it starts in. One MONTHLY form per employee and month (as before); a weekly
 * or custom form once per exact period.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_evaluations', function (Blueprint $table) {
            $table->string('period_type', 16)->default('monthly'); // monthly | weekly | custom
            $table->date('period_start')->nullable();               // null for monthly
            $table->date('period_end')->nullable();
            $table->dropUnique(['cycle_id', 'employee_id']);
        });

        DB::unprepared(<<<'SQL'
            CREATE UNIQUE INDEX employee_evaluations_one_monthly
                ON employee_evaluations (cycle_id, employee_id) WHERE period_type = 'monthly';
            CREATE UNIQUE INDEX employee_evaluations_one_per_period
                ON employee_evaluations (employee_id, period_start, period_end) WHERE period_type <> 'monthly';
            ALTER TABLE employee_evaluations ADD CONSTRAINT employee_evaluations_period_check CHECK (
                (period_type = 'monthly' AND period_start IS NULL AND period_end IS NULL)
                OR (period_type IN ('weekly', 'custom') AND period_start IS NOT NULL AND period_end >= period_start)
            );
        SQL);
    }

    public function down(): void
    {
        // Weekly / custom forms cannot fit the old "one form per month" rule: refuse rather than delete grades.
        if (DB::table('employee_evaluations')->where('period_type', '<>', 'monthly')->exists()) {
            throw new RuntimeException('Weekly or custom evaluations exist; this migration cannot be rolled back.');
        }

        DB::unprepared(<<<'SQL'
            DROP INDEX employee_evaluations_one_monthly;
            DROP INDEX employee_evaluations_one_per_period;
            ALTER TABLE employee_evaluations DROP CONSTRAINT employee_evaluations_period_check;
        SQL);

        Schema::table('employee_evaluations', function (Blueprint $table) {
            $table->dropColumn(['period_type', 'period_start', 'period_end']);
            $table->unique(['cycle_id', 'employee_id']);
        });
    }
};
