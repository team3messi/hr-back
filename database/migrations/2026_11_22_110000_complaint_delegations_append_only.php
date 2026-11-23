<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Complaints\Services\ComplaintCrypt;

/**
 * G-19 (owner, 2026-11-22): CEO complaint delegations are APPEND-ONLY. A revocation is a new row
 * (kind = revocation, revokes_delegation_id = the grant) carrying who revoked and when; the grant row never changes.
 * The database refuses UPDATE (added here), DELETE and TRUNCATE (already refused since the complaints tables were created). The reason is encrypted with the dedicated complaints key (H-22):
 * existing plaintext reasons are encrypted here, before the guard exists. Grant / revoke are logged in the complaint
 * access log (never audit_logs).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('complaint_delegations', function (Blueprint $table) {
            $table->string('kind', 16)->default('grant');
            $table->foreignUuid('revokes_delegation_id')->nullable()->unique()->constrained('complaint_delegations');
        });

        // V2's "no new owner delegation" rule was CHECK (channel = 'ceo' OR revoked_at IS NOT NULL); with append-only
        // rows a revoked legacy owner GRANT no longer carries revoked_at, so the rule becomes an INSERT guard instead:
        // a new owner-channel grant is refused; legacy rows stay as they are.
        DB::statement('ALTER TABLE complaint_delegations DROP CONSTRAINT IF EXISTS complaint_delegations_no_new_owner');
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION hr_complaint_delegations_no_new_owner() RETURNS trigger AS $$
            BEGIN
                IF NEW.kind = 'grant' AND NEW.channel <> 'ceo' THEN
                    RAISE EXCEPTION 'complaint delegations: only the ceo channel can be granted (V2)';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER complaint_delegations_no_new_owner BEFORE INSERT ON complaint_delegations
                FOR EACH ROW EXECUTE FUNCTION hr_complaint_delegations_no_new_owner();
        SQL);

        // Existing revocations become revocation rows; their grant rows go back to "never changed".
        $revoked = DB::table('complaint_delegations')->whereNotNull('revoked_at')->get();
        foreach ($revoked as $grant) {
            DB::table('complaint_delegations')->insert([
                'id' => (string) Str::uuid7(),
                'kind' => 'revocation',
                'revokes_delegation_id' => $grant->id,
                'channel' => $grant->channel,
                'delegator_user_id' => $grant->delegator_user_id,
                'delegate_user_id' => $grant->delegate_user_id,
                'starts_on' => $grant->starts_on,
                'ends_on' => $grant->ends_on,
                'reason' => null,
                'revoked_at' => $grant->revoked_at,
                'revoked_by_user_id' => $grant->revoked_by_user_id,
                'created_at' => $grant->revoked_at,
                'updated_at' => $grant->revoked_at,
            ]);
            DB::table('complaint_delegations')->where('id', $grant->id)->update(['revoked_at' => null, 'revoked_by_user_id' => null]);
        }

        // Encrypt existing plaintext reasons with the complaints key (only possible before the append-only guard).
        $plain = DB::table('complaint_delegations')->whereNotNull('reason')->where('reason', '<>', '')->get(['id', 'reason']);
        if ($plain->isNotEmpty()) {
            $crypt = app(ComplaintCrypt::class);
            foreach ($plain as $row) {
                DB::table('complaint_delegations')->where('id', $row->id)->update(['reason' => $crypt->encryptString((string) $row->reason)]);
            }
        }

        DB::statement("ALTER TABLE complaint_delegations ADD CONSTRAINT complaint_delegations_kind CHECK (
            (kind = 'grant' AND revokes_delegation_id IS NULL AND revoked_at IS NULL AND revoked_by_user_id IS NULL)
            OR (kind = 'revocation' AND revokes_delegation_id IS NOT NULL AND revoked_at IS NOT NULL AND revoked_by_user_id IS NOT NULL))");

        // DELETE and TRUNCATE are already refused (hr_block_changes); add UPDATE.
        DB::unprepared('CREATE TRIGGER complaint_delegations_no_update BEFORE UPDATE ON complaint_delegations FOR EACH ROW EXECUTE FUNCTION hr_block_changes()');
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS complaint_delegations_no_update ON complaint_delegations');
        DB::unprepared('DROP TRIGGER IF EXISTS complaint_delegations_no_new_owner ON complaint_delegations; DROP FUNCTION IF EXISTS hr_complaint_delegations_no_new_owner();');
        DB::statement('ALTER TABLE complaint_delegations DROP CONSTRAINT IF EXISTS complaint_delegations_kind');
        Schema::table('complaint_delegations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('revokes_delegation_id');
            $table->dropColumn('kind');
        });
    }
};
