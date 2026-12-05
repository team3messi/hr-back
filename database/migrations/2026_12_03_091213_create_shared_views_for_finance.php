<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE SCHEMA IF NOT EXISTS shared');

        DB::statement(<<<'SQL'
            CREATE OR REPLACE VIEW shared.users_v AS
            SELECT u.id, u.employee_id, u.name, u.email, u.is_active
            FROM public.users u
        SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE VIEW shared.departments_v AS
            SELECT id, parent_id, manager_employee_id, code, name_ar, name_en, is_active
            FROM public.departments
        SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE VIEW shared.employees_v AS
            SELECT id, employee_number, full_name_ar, full_name_en,
                   department_id, job_title_id, status
            FROM public.employees
            WHERE deleted_at IS NULL
        SQL);

        // Grant only where the finance role exists (absent in hr_test / CI).
        DB::statement(<<<'SQL'
            DO $$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'finance_app') THEN
                    GRANT USAGE ON SCHEMA shared TO finance_app;
                    GRANT SELECT ON ALL TABLES IN SCHEMA shared TO finance_app;
                END IF;
            END
            $$
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP VIEW IF EXISTS shared.employees_v');
        DB::statement('DROP VIEW IF EXISTS shared.departments_v');
        DB::statement('DROP VIEW IF EXISTS shared.users_v');
    }
};
