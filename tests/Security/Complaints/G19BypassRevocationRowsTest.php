<?php

declare(strict_types=1);

/*
 * BYPASS PROBE. Target: tests/Security/Complaints/. G-19 (append-only delegations; revocation = new row; encrypted reason).
 * Code: database/migrations/2026_11_22_110000_complaint_delegations_append_only.php:29-40 (INSERT trigger checks only
 * "a new GRANT must be the ceo channel") and :80-82 (CHECK: a revocation row only needs revokes_delegation_id, revoked_at,
 * revoked_by_user_id non-null). Nothing at the DB level ties a revocation row to its grant: it may revoke ANOTHER
 * revocation row, name a revoker who is not the grant's delegator, or carry other delegator / delegate / dates than the
 * grant, so the append-only history can be forged by an INSERT (which the trigger allows) instead of an UPDATE.
 * App level (RevokeComplaintDelegation.php:26-28) is correct: only the delegator, only an unrevoked grant.
 * SAFE (hardening; decision decides whether the DB must enforce it): each forged INSERT → QueryException.
 * Plus: the reason never decrypts with APP_KEY (Crypt) — the dedicated key only.
 */

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
    $this->delegate = CoreWorld::user($this->w->gm);
    Sanctum::actingAs($this->w->ceo);
    $this->grantId = (string) $this->postJson('/api/v1/complaint-delegations', [
        'channel' => 'ceo', 'delegate_user_id' => $this->delegate->id,
        'starts_on' => '2026-11-22', 'ends_on' => '2026-11-27', 'reason' => 'Travel abroad',
    ])->assertCreated()->json('data.id');
});

function g19bRevocation(string $revokes, array $override = []): array
{
    $grant = DB::table('complaint_delegations')->where('id', $revokes)->first();

    return [
        'id' => (string) Str::uuid7(), 'kind' => 'revocation', 'revokes_delegation_id' => $revokes,
        'channel' => $grant->channel, 'delegator_user_id' => $grant->delegator_user_id, 'delegate_user_id' => $grant->delegate_user_id,
        'starts_on' => $grant->starts_on, 'ends_on' => $grant->ends_on, 'reason' => null,
        'revoked_at' => now(), 'revoked_by_user_id' => $grant->delegator_user_id, 'created_at' => now(), 'updated_at' => now(),
        ...$override,
    ];
}

it('BYPASS G-19: a revocation row naming a revoker other than the grant\'s delegator is refused by the database', function () {
    expect(fn () => DB::transaction(fn () => DB::table('complaint_delegations')->insert(
        g19bRevocation($this->grantId, ['revoked_by_user_id' => $this->w->hr->id]),
    )))->toThrow(QueryException::class);
});

it('BYPASS G-19: a revocation row whose delegator / delegate / dates differ from its grant is refused', function () {
    foreach ([['delegate_user_id' => $this->w->hr->id], ['delegator_user_id' => $this->w->hr->id, 'revoked_by_user_id' => $this->w->hr->id], ['ends_on' => '2027-12-31']] as $override) {
        expect(fn () => DB::transaction(fn () => DB::table('complaint_delegations')->insert(g19bRevocation($this->grantId, $override))))
            ->toThrow(QueryException::class);
    }
});

it('BYPASS G-19: a revocation of a revocation row is refused', function () {
    Sanctum::actingAs($this->w->ceo);
    $this->postJson("/api/v1/complaint-delegations/{$this->grantId}/revoke")->assertOk();
    $revocationId = (string) DB::table('complaint_delegations')->where('revokes_delegation_id', $this->grantId)->value('id');

    expect($this->postJson("/api/v1/complaint-delegations/{$revocationId}/revoke")->status())->toBeIn([403, 404, 422]);
    expect(fn () => DB::transaction(fn () => DB::table('complaint_delegations')->insert(g19bRevocation($revocationId))))
        ->toThrow(QueryException::class);
});

it('BYPASS G-19 guard: the stored reason does not decrypt with APP_KEY', function () {
    $raw = (string) DB::table('complaint_delegations')->where('id', $this->grantId)->value('reason');
    expect(fn () => Crypt::decryptString($raw))->toThrow(DecryptException::class);
});
