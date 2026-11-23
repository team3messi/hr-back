<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (frontend triage B1-3, owner-approved docs/FRONTEND_REQUESTS_TRIAGE.md; V15, V16, V23; auditor 2,
 * 2026-11-23). Target: tests/Security/Frontend/. Written from the triage answer and the V-rules only (no worker code):
 *   GET /api/v1/complaint-access-logs gains `from`, `to` and `action` filters; they only NARROW what the viewer already
 *   sees; never a filter by user (V23).
 * Pinned here (equivalence with the unfiltered list, so nothing is re-typed):
 *  - `from` / `to` (Y-m-d, inclusive): the rows are exactly the unfiltered rows whose occurred_at date is in range;
 *  - `action`: the rows are exactly the unfiltered rows whose DISPLAYED action equals it. The Deputy sees only
 *    viewed / updated for complaints it doesn't handle (V16), so filtering by a real action (escalated, forwarded,
 *    level_raised, disclosed, closed, filed) never isolates those entries: it gives the same rows as the displayed
 *    value, i.e. none, or a 422 (an unknown value);
 *  - any user filter (user_id, actor, user, actor_id) is ignored (same rows as unfiltered) or refused (422); it never
 *    narrows to one person;
 *  - a complaint where the Deputy is a party never appears, whatever the filters; non-Deputy viewers stay 403.
 * Tagged: fails today wherever a filter is ignored (from / to / action do not narrow).
 */

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Modules\Complaints\Services\ComplaintReference;

require_once dirname(__DIR__, 2).'/Feature/Complaints/Matrix/MatrixDataset.php';
require_once dirname(__DIR__, 2).'/Feature/Complaints/Matrix/MatrixHelpers.php';

function b13Get(array $u, array $query): TestResponse
{
    cmxActingAs($u['DEP']);

    return test()->getJson('/api/v1/complaint-access-logs?'.http_build_query([...$query, 'per_page' => 100]));
}

/** @return list<array<string, mixed>> */
function b13Rows(TestResponse $r): array
{
    expect($r->status())->toBe(200, 'setup: the oversight list answered '.$r->status());

    return array_values((array) $r->json('data'));
}

/** @param list<array<string, mixed>> $rows @return list<string> */
function b13Ids(array $rows): array
{
    $ids = array_map(fn (array $row): string => (string) $row['id'], $rows);
    sort($ids);

    return $ids;
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->travelTo('2026-11-10 10:00:00');
    $this->org = cmxOrg();
    $this->u = $this->org['users'];
    $this->early = cmxScenario($this->org, 'N', 'escalated');   // filed, viewed, escalated on 2026-11-10
    $this->travelTo('2026-11-18 10:00:00');
    $this->mid = cmxScenario($this->org, 'C', 'disclosed');     // taken, closed, disclosed on 2026-11-18
    $this->travelTo('2026-11-22 10:00:00');
    $this->late = cmxScenario($this->org, 'N', 'forwarded');    // 2026-11-22
    $this->against = cmxScenario($this->org, 'DF', 'open');     // the Deputy is a party: never in its oversight
    $this->all = b13Rows(b13Get($this->u, []));
    expect($this->all)->not->toBeEmpty('setup: the oversight list is empty');
});

it('B1-3: from / to narrow to exactly the entries of those days (inclusive), never more', function () {
    $cases = [['from' => '2026-11-18'], ['to' => '2026-11-18'], ['from' => '2026-11-18', 'to' => '2026-11-18'], ['from' => '2026-11-11', 'to' => '2026-11-17']];
    $fail = [];
    foreach ($cases as $q) {
        $want = b13Ids(array_values(array_filter($this->all, function (array $row) use ($q): bool {
            $day = substr((string) $row['occurred_at'], 0, 10);

            return (! isset($q['from']) || $day >= $q['from']) && (! isset($q['to']) || $day <= $q['to']);
        })));
        $got = b13Ids(b13Rows(b13Get($this->u, $q)));
        if ($got !== $want) {
            $fail[] = json_encode($q).': '.count($got).' rows, expected '.count($want);
        }
    }
    expect($fail)->toBe([], "B1-3:\n".implode("\n", $fail));
});

it('B1-3: action narrows on the DISPLAYED action only; a real (masked) action never isolates entries', function () {
    $fail = [];
    foreach (['viewed', 'updated', 'escalated', 'forwarded', 'level_raised', 'disclosed', 'closed', 'filed', 'taken'] as $action) {
        $r = b13Get($this->u, ['action' => $action]);
        if ($r->status() === 422) {
            continue; // an action the viewer never sees may be refused
        }
        $want = b13Ids(array_values(array_filter($this->all, fn (array $row): bool => ($row['action'] ?? null) === $action)));
        $got = b13Ids(b13Rows($r));
        if ($got !== $want) {
            $fail[] = "action={$action}: ".count($got).' rows, the displayed rows with that action are '.count($want);
        }
    }
    $byAction = array_count_values(array_map(fn (array $row): string => (string) $row['action'], $this->all));
    if (count($byAction) < 2) {
        $fail[] = 'setup: every displayed entry has the same action, so no action filter can narrow in this world';
    }
    expect($fail)->toBe([], "B1-3:\n".implode("\n", $fail));
});

it('B1-3 (V23): no filter narrows to one user; the Deputy\'s own party complaint never appears; others stay 403', function () {
    $ref = app(ComplaintReference::class);
    $p = $this->u['P'];
    foreach ([['user_id' => $p->id], ['actor' => 'user'], ['user' => $p->id], ['actor_id' => $p->id], ['user_name' => $p->name]] as $q) {
        $r = b13Get($this->u, [...$q, 'from' => '2026-11-01']);
        if ($r->status() !== 422) {
            expect(b13Ids(b13Rows($r)))->toBe(b13Ids(b13Rows(b13Get($this->u, ['from' => '2026-11-01']))), 'V23: '.json_encode($q).' narrows the oversight');
        }
    }
    foreach ([[], ['from' => '2026-11-22'], ['action' => 'viewed'], ['complaint_ref' => $ref->of($this->against->id)]] as $q) {
        $body = (string) b13Get($this->u, $q)->getContent();
        expect(str_contains($body, $ref->of($this->against->id)) || str_contains($body, $this->against->id))
            ->toBeFalse('V16: the Deputy sees its own party complaint with '.json_encode($q));
    }
    foreach (['CEO', 'H1', 'SA', 'P'] as $key) {
        cmxActingAs($this->u[$key]);
        expect(test()->getJson('/api/v1/complaint-access-logs?from=2026-11-01&action=viewed')->status())->toBe(403, "B1-3: {$key} opened the oversight with filters");
    }
    // this test passes today only because from / to / action are ignored; it is tagged with the filters it depends on
    expect(b13Ids(b13Rows(b13Get($this->u, ['from' => '2026-11-22']))))->not->toBe(b13Ids($this->all), 'setup: from does not narrow yet');
});
