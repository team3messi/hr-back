<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (Phase 10 §7, Low). G-19, rewritten after the owner's decision (PHASE_10_PLAN §6b "Owner decisions on
 * the auditor's review"): CEO complaint delegations (grant / revoke) are logged in the COMPLAINT ACCESS LOG, never in
 * audit_logs; `complaint_delegations` is APPEND-ONLY at the database level (no UPDATE, no DELETE; a revocation is a new
 * row); the delegation reason is ENCRYPTED like other complaint text (the dedicated complaints key, H-22).
 * Scenario (finding): whoever has DB or app access silently re-points or extends an active delegation, nobody can tell
 * who handled the CEO channel when, and the reason sits in clear.
 * ASSUMPTION (contract silent on names): the access-log rows carry the delegation id in `meta`; their `action` names
 * are the worker's choice (the test only requires one row per grant and per revoke, by the CEO).
 */

use Illuminate\Database\QueryException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Modules\Complaints\Contracts\ComplaintVisibility;
use Modules\Complaints\Enums\ViewerRole;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
    $this->delegate = CoreWorld::user($this->w->gm);
});

function g19Grant($test, string $reason = 'Travel'): string
{
    Sanctum::actingAs($test->w->ceo);

    return (string) $test->postJson('/api/v1/complaint-delegations', [
        'channel' => 'ceo', 'delegate_user_id' => $test->delegate->id,
        'starts_on' => '2026-11-22', 'ends_on' => '2026-11-27', 'reason' => $reason,
    ])->assertCreated()->json('data.id');
}

function g19AccessLogRows(string $delegationId, string $userId): int
{
    return DB::table('complaint_access_logs')->where('user_id', $userId)->get()
        ->filter(fn ($row): bool => str_contains((string) $row->meta, $delegationId))->count();
}

it('G-19 (a)(b): granting and revoking a CEO delegation are logged in the complaint access log, never in audit_logs', function () {
    $id = g19Grant($this);
    expect(g19AccessLogRows($id, $this->w->ceo->id))->toBe(1, 'G-19: the grant is not in the complaint access log');

    $this->postJson("/api/v1/complaint-delegations/{$id}/revoke")->assertOk();
    expect(g19AccessLogRows($id, $this->w->ceo->id))->toBe(2, 'G-19: the revocation is not in the complaint access log');

    $audit = DB::table('audit_logs')->get()->filter(fn ($r): bool => $r->subject_id === $id || str_contains((string) json_encode($r), $id));
    expect($audit)->toBeEmpty('G-19: a complaint delegation reached audit_logs');
});

it('G-19 (c): complaint_delegations is append-only: no UPDATE, no DELETE; a revocation is a new row', function () {
    $id = g19Grant($this);
    $other = CoreWorld::user($this->w->gm);

    foreach ([['delegate_user_id' => $other->id], ['ends_on' => '2027-12-31'], ['revoked_at' => now()]] as $change) {
        expect(fn () => DB::transaction(fn () => DB::table('complaint_delegations')->where('id', $id)->update($change)))->toThrow(QueryException::class); // savepoint (slave1)
    }
    expect(fn () => DB::transaction(fn () => DB::table('complaint_delegations')->where('id', $id)->delete()))->toThrow(QueryException::class);

    $before = DB::table('complaint_delegations')->count();
    $original = (array) DB::table('complaint_delegations')->where('id', $id)->first();
    Sanctum::actingAs($this->w->ceo);
    $this->postJson("/api/v1/complaint-delegations/{$id}/revoke")->assertOk();
    expect(DB::table('complaint_delegations')->count())->toBe($before + 1, 'G-19: the revocation did not add a row')
        ->and((array) DB::table('complaint_delegations')->where('id', $id)->first())->toBe($original, 'G-19: the revocation changed the original row');
});

it('G-19 (c) guard: after a revocation the delegate is no longer a CEO-channel handler', function () {
    $id = g19Grant($this);
    $c = CoreWorld::file($this->w->employee, [$this->w->hr]); // against HR → very confidential (CEO channel)
    $vis = app(ComplaintVisibility::class);
    expect($vis->viewerRole($this->delegate->fresh(), $c))->toBe(ViewerRole::Handler);

    Sanctum::actingAs($this->w->ceo);
    $this->postJson("/api/v1/complaint-delegations/{$id}/revoke")->assertOk();
    expect($vis->viewerRole($this->delegate->fresh(), $c->refresh()))->toBe(ViewerRole::None);
});

it('G-19 (d): the delegation reason is encrypted with the complaints key (not plaintext, not APP_KEY)', function () {
    $id = g19Grant($this, 'Medical treatment abroad');
    $raw = (string) DB::table('complaint_delegations')->where('id', $id)->value('reason');

    $key = (string) config('hr.complaints.key');
    $crypt = new Encrypter(base64_decode(Str::after($key, 'base64:'), true) ?: '', (string) config('app.cipher'));
    expect($raw)->not->toBe('Medical treatment abroad')
        ->and($crypt->decryptString($raw))->toBe('Medical treatment abroad');
});
