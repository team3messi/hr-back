<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 9 / V20b (review): executive seats are held by a PERSON, not an account.
 * - A seat requires an account linked to an employee record (no employee-less CEO / Deputy accounts, which would also
 *   escape the party / subject checks);
 * - UNIQUE (employee_id): one person can't hold both seats through two accounts.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE executive_seats ADD COLUMN employee_id uuid REFERENCES employees (id) ON DELETE RESTRICT;
            UPDATE executive_seats s SET employee_id = u.employee_id FROM users u WHERE u.id = s.user_uuid;
            DELETE FROM executive_seats WHERE employee_id IS NULL; -- dev data only; such seats are no longer allowed
            ALTER TABLE executive_seats ALTER COLUMN employee_id SET NOT NULL;
            ALTER TABLE executive_seats ADD CONSTRAINT executive_seats_employee_id_key UNIQUE (employee_id);

            CREATE OR REPLACE FUNCTION hr_sync_executive_seats() RETURNS trigger AS $$
            DECLARE
                seat_name text;
                holder_employee uuid;
            BEGIN
                IF TG_OP IN ('DELETE', 'UPDATE') THEN
                    SELECT name INTO seat_name FROM roles WHERE id = OLD.role_id AND name IN ('ceo', 'deputy_ceo');
                    IF seat_name IS NOT NULL THEN
                        DELETE FROM executive_seats WHERE seat = seat_name AND user_uuid = OLD.model_uuid;
                    END IF;
                    IF TG_OP = 'DELETE' THEN
                        RETURN OLD;
                    END IF;
                END IF;

                SELECT name INTO seat_name FROM roles WHERE id = NEW.role_id AND name IN ('ceo', 'deputy_ceo');
                IF seat_name IS NOT NULL THEN
                    SELECT employee_id INTO holder_employee FROM users WHERE id = NEW.model_uuid;
                    IF holder_employee IS NULL THEN
                        RAISE EXCEPTION 'executive seat % requires an account linked to an employee', seat_name
                            USING ERRCODE = 'check_violation', CONSTRAINT = 'executive_seats_requires_employee';
                    END IF;
                    INSERT INTO executive_seats (seat, user_uuid, employee_id) VALUES (seat_name, NEW.model_uuid, holder_employee);
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            -- An account that holds a seat can't be unlinked from (or moved to another) employee behind the seat's back.
            CREATE OR REPLACE FUNCTION hr_guard_seat_holder_employee() RETURNS trigger AS $$
            BEGIN
                IF NEW.employee_id IS DISTINCT FROM OLD.employee_id
                    AND EXISTS (SELECT 1 FROM executive_seats WHERE user_uuid = NEW.id) THEN
                    RAISE EXCEPTION 'the employee link of an executive seat holder can not change'
                        USING ERRCODE = 'check_violation', CONSTRAINT = 'executive_seats_holder_employee_locked';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER users_seat_holder_employee BEFORE UPDATE OF employee_id ON users
                FOR EACH ROW EXECUTE FUNCTION hr_guard_seat_holder_employee();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS users_seat_holder_employee ON users;
            DROP FUNCTION IF EXISTS hr_guard_seat_holder_employee();
            ALTER TABLE executive_seats DROP CONSTRAINT IF EXISTS executive_seats_employee_id_key;
            ALTER TABLE executive_seats DROP COLUMN IF EXISTS employee_id;
        SQL);
    }
};
