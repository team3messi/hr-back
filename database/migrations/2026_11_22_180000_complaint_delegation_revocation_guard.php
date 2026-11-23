<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Security audit G-19 hardening (security review bypass probes, 2026-11-22): a revocation row must revoke a GRANT (not another
 * revocation), copy that grant's channel, delegator, delegate and dates exactly, and be made by the grant's delegator
 * (only the delegator revokes: RevokeComplaintDelegation). Enforced in the database, so a raw INSERT can't forge one.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION hr_complaint_delegation_revocation_guard() RETURNS trigger AS $$
            DECLARE g complaint_delegations%ROWTYPE;
            BEGIN
                IF NEW.kind <> 'revocation' THEN
                    RETURN NEW;
                END IF;
                SELECT * INTO g FROM complaint_delegations WHERE id = NEW.revokes_delegation_id;
                IF NOT FOUND OR g.kind <> 'grant'
                    OR NEW.channel IS DISTINCT FROM g.channel
                    OR NEW.delegator_user_id IS DISTINCT FROM g.delegator_user_id
                    OR NEW.delegate_user_id IS DISTINCT FROM g.delegate_user_id
                    OR NEW.starts_on IS DISTINCT FROM g.starts_on
                    OR NEW.ends_on IS DISTINCT FROM g.ends_on
                    OR NEW.revoked_by_user_id IS DISTINCT FROM g.delegator_user_id THEN
                    RAISE EXCEPTION 'complaint delegations: a revocation must copy its grant and be made by its delegator (G-19)';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER complaint_delegations_revocation_guard BEFORE INSERT ON complaint_delegations
                FOR EACH ROW EXECUTE FUNCTION hr_complaint_delegation_revocation_guard();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS complaint_delegations_revocation_guard ON complaint_delegations; DROP FUNCTION IF EXISTS hr_complaint_delegation_revocation_guard();');
    }
};
