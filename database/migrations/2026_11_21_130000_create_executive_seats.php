<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 9 / V20: at most ONE CEO and ONE Deputy CEO, never the same person, enforced by the DATABASE (not only by the
 * application). `executive_seats` mirrors who holds the `ceo` / `deputy_ceo` roles:
 * - PRIMARY KEY (seat) → a second holder of the same seat fails;
 * - UNIQUE (user_uuid) → the same person can't hold both seats.
 * A trigger on model_has_roles keeps it in sync inside the same transaction, so concurrent grants can't both succeed.
 * Changing the holder = remove the role from the old person first.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE executive_seats (
                seat varchar(16) PRIMARY KEY CHECK (seat IN ('ceo', 'deputy_ceo')),
                user_uuid uuid NOT NULL UNIQUE REFERENCES users (id) ON DELETE CASCADE,
                assigned_at timestamptz NOT NULL DEFAULT now()
            );

            CREATE OR REPLACE FUNCTION hr_sync_executive_seats() RETURNS trigger AS $$
            DECLARE
                seat_name text;
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    SELECT name INTO seat_name FROM roles WHERE id = NEW.role_id AND name IN ('ceo', 'deputy_ceo');
                    IF seat_name IS NOT NULL THEN
                        INSERT INTO executive_seats (seat, user_uuid) VALUES (seat_name, NEW.model_uuid);
                    END IF;
                    RETURN NEW;
                ELSIF TG_OP = 'DELETE' THEN
                    SELECT name INTO seat_name FROM roles WHERE id = OLD.role_id AND name IN ('ceo', 'deputy_ceo');
                    IF seat_name IS NOT NULL THEN
                        DELETE FROM executive_seats WHERE seat = seat_name AND user_uuid = OLD.model_uuid;
                    END IF;
                    RETURN OLD;
                ELSE -- UPDATE (role rows are normally deleted + inserted; handle it anyway)
                    SELECT name INTO seat_name FROM roles WHERE id = OLD.role_id AND name IN ('ceo', 'deputy_ceo');
                    IF seat_name IS NOT NULL THEN
                        DELETE FROM executive_seats WHERE seat = seat_name AND user_uuid = OLD.model_uuid;
                    END IF;
                    SELECT name INTO seat_name FROM roles WHERE id = NEW.role_id AND name IN ('ceo', 'deputy_ceo');
                    IF seat_name IS NOT NULL THEN
                        INSERT INTO executive_seats (seat, user_uuid) VALUES (seat_name, NEW.model_uuid);
                    END IF;
                    RETURN NEW;
                END IF;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER model_has_roles_executive_seats
                AFTER INSERT OR UPDATE OR DELETE ON model_has_roles FOR EACH ROW EXECUTE FUNCTION hr_sync_executive_seats();
        SQL);

        // Existing holders (dev/test data): fails loudly if the data already breaks the rule.
        DB::statement("
            INSERT INTO executive_seats (seat, user_uuid)
            SELECT r.name, m.model_uuid FROM model_has_roles m JOIN roles r ON r.id = m.role_id
            WHERE r.name IN ('ceo', 'deputy_ceo')");
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS model_has_roles_executive_seats ON model_has_roles; DROP FUNCTION IF EXISTS hr_sync_executive_seats(); DROP TABLE IF EXISTS executive_seats;');
    }
};
