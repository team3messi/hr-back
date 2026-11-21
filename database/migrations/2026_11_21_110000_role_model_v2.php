<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 9 / V1–V2 (docs/PHASE_9_PLAN.md): Administration is merged into HR; the owner and auditor roles are removed;
 * complaints against the CEO go to the Deputy CEO.
 *
 * - holders of `administration` get `hr`; `administration`, `owner` and `auditor` roles are deleted;
 * - approval chain / instance steps with role `administration` now target `hr`;
 * - complaint channel `administration` → `hr`, channel `owner` → `deputy_ceo`, level `owner` → `ceo_accused`;
 * - owner-channel complaint delegations are revoked, and the delegation channel is CEO-only.
 *
 * Forward-only in production; down() restores the value names (not the deleted role rows).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $hr = DB::table('roles')->where('name', 'hr')->where('guard_name', 'web')->value('id');
            $administration = DB::table('roles')->where('name', 'administration')->where('guard_name', 'web')->value('id');

            if ($administration !== null && $hr !== null) {
                DB::statement('
                    INSERT INTO model_has_roles (role_id, model_type, model_uuid)
                    SELECT ?, model_type, model_uuid FROM model_has_roles WHERE role_id = ?
                    ON CONFLICT DO NOTHING', [$hr, $administration]);
            }

            $obsolete = DB::table('roles')->whereIn('name', ['administration', 'owner', 'auditor'])->pluck('id');
            DB::table('model_has_roles')->whereIn('role_id', $obsolete)->delete();
            DB::table('role_has_permissions')->whereIn('role_id', $obsolete)->delete();
            DB::table('roles')->whereIn('id', $obsolete)->delete();

            DB::table('approval_chain_steps')->where('approver_role', 'administration')->update(['approver_role' => 'hr']);

            // approval_instance_steps and complaints have guard triggers only for some columns; these are value renames.
            DB::table('approval_instance_steps')->where('approver_role', 'administration')->update(['approver_role' => 'hr']);
            DB::table('approval_instance_steps')->where('assigned_role', 'administration')->update(['assigned_role' => 'hr']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE complaints DROP CONSTRAINT complaints_level_values;
            ALTER TABLE complaints DROP CONSTRAINT complaints_channel_values;
            ALTER TABLE complaint_parties DROP CONSTRAINT complaint_parties_forced_level;
            ALTER TABLE complaint_delegations DROP CONSTRAINT complaint_delegations_channel;

            -- Value renames bypass the complaint guard (closed complaints are frozen by design, but this is a schema change).
            ALTER TABLE complaints DISABLE TRIGGER complaints_guard;
            UPDATE complaints SET level = 'ceo_accused' WHERE level = 'owner';
            UPDATE complaints SET minimum_level = 'ceo_accused' WHERE minimum_level = 'owner';
            UPDATE complaints SET channel = 'hr' WHERE channel = 'administration';
            UPDATE complaints SET channel = 'deputy_ceo' WHERE channel = 'owner';
            ALTER TABLE complaints ENABLE TRIGGER complaints_guard;

            ALTER TABLE complaint_parties DISABLE TRIGGER complaint_parties_append_only;
            UPDATE complaint_parties SET forced_level = 'ceo_accused' WHERE forced_level = 'owner';
            ALTER TABLE complaint_parties ENABLE TRIGGER complaint_parties_append_only;

            ALTER TABLE complaint_level_changes DISABLE TRIGGER complaint_level_changes_append_only;
            UPDATE complaint_level_changes SET from_level = 'ceo_accused' WHERE from_level = 'owner';
            UPDATE complaint_level_changes SET to_level = 'ceo_accused' WHERE to_level = 'owner';
            UPDATE complaint_level_changes SET from_channel = 'hr' WHERE from_channel = 'administration';
            UPDATE complaint_level_changes SET to_channel = 'hr' WHERE to_channel = 'administration';
            UPDATE complaint_level_changes SET from_channel = 'deputy_ceo' WHERE from_channel = 'owner';
            UPDATE complaint_level_changes SET to_channel = 'deputy_ceo' WHERE to_channel = 'owner';
            ALTER TABLE complaint_level_changes ENABLE TRIGGER complaint_level_changes_append_only;

            UPDATE complaint_delegations SET revoked_at = now() WHERE channel = 'owner' AND revoked_at IS NULL;
            ALTER TABLE complaint_delegations ADD CONSTRAINT complaint_delegations_channel CHECK (channel IN ('ceo', 'owner'));
            ALTER TABLE complaint_delegations ADD CONSTRAINT complaint_delegations_no_new_owner CHECK (channel = 'ceo' OR revoked_at IS NOT NULL);

            ALTER TABLE complaints
                ADD CONSTRAINT complaints_level_values CHECK (level IN ('normal', 'confidential', 'very_confidential', 'ceo_accused')
                    AND minimum_level IN ('normal', 'confidential', 'very_confidential', 'ceo_accused')),
                ADD CONSTRAINT complaints_channel_values CHECK (channel IN ('department_manager', 'hr', 'ceo', 'deputy_ceo'));
            ALTER TABLE complaint_parties ADD CONSTRAINT complaint_parties_forced_level CHECK (forced_level IN ('normal', 'confidential', 'very_confidential', 'ceo_accused'));

            CREATE OR REPLACE FUNCTION hr_level_rank(level text) RETURNS int AS $$
                SELECT CASE level WHEN 'normal' THEN 0 WHEN 'confidential' THEN 1 WHEN 'very_confidential' THEN 2 WHEN 'ceo_accused' THEN 3 WHEN 'owner' THEN 3 END
            $$ LANGUAGE sql IMMUTABLE;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE complaints DROP CONSTRAINT complaints_level_values;
            ALTER TABLE complaints DROP CONSTRAINT complaints_channel_values;
            ALTER TABLE complaint_parties DROP CONSTRAINT complaint_parties_forced_level;
            ALTER TABLE complaint_delegations DROP CONSTRAINT complaint_delegations_no_new_owner;

            ALTER TABLE complaints DISABLE TRIGGER complaints_guard;
            UPDATE complaints SET level = 'owner' WHERE level = 'ceo_accused';
            UPDATE complaints SET minimum_level = 'owner' WHERE minimum_level = 'ceo_accused';
            UPDATE complaints SET channel = 'administration' WHERE channel = 'hr';
            UPDATE complaints SET channel = 'owner' WHERE channel = 'deputy_ceo';
            ALTER TABLE complaints ENABLE TRIGGER complaints_guard;
            ALTER TABLE complaint_parties DISABLE TRIGGER complaint_parties_append_only;
            UPDATE complaint_parties SET forced_level = 'owner' WHERE forced_level = 'ceo_accused';
            ALTER TABLE complaint_parties ENABLE TRIGGER complaint_parties_append_only;

            ALTER TABLE complaints
                ADD CONSTRAINT complaints_level_values CHECK (level IN ('normal', 'confidential', 'very_confidential', 'owner')
                    AND minimum_level IN ('normal', 'confidential', 'very_confidential', 'owner')),
                ADD CONSTRAINT complaints_channel_values CHECK (channel IN ('department_manager', 'administration', 'ceo', 'owner'));
            ALTER TABLE complaint_parties ADD CONSTRAINT complaint_parties_forced_level CHECK (forced_level IN ('normal', 'confidential', 'very_confidential', 'owner'));
        SQL);
        DB::table('approval_chain_steps')->where('approver_role', 'hr')->update(['approver_role' => 'administration']);
    }
};
