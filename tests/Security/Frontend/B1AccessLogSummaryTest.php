<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (frontend triage B1-4, owner-approved docs/FRONTEND_REQUESTS_TRIAGE.md; V15, V16, V23; auditor 2,
 * 2026-11-23). Target: tests/Security/Frontend/. Written from the triage answer and the V-rules only (no worker code):
 *   GET /api/v1/complaint-access-logs/summary: per opaque reference, the entry count and the last access; no complaint
 *   data, no per-user totals.
 * CONTRACT used here (ASSUMPTION on the key names; the lead pins them, adjust b14Count()/b14Last() only):
 *   rows {complaint_ref, entry_count, last_access_at} (page-paginated or a plain list), the Deputy CEO only (others 403,
 *   as the list). EQUIVALENCE with the oversight list: the set of references == the references the Deputy's list shows;
 *   for each, entry_count == meta.total of GET complaint-access-logs?complaint_ref=<ref> and last_access_at == the
 *   newest occurred_at there. So a complaint where the Deputy is a party never appears, and nothing is counted that the
 *   list hides. No row carries a complaint id, number, level, channel, person, user id or name, nor any per-user count.
 * Tagged: fails today (the route does not exist; `summary` is not a uuid, so 404 or 405).
 */

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Modules\Complaints\Services\ComplaintReference;

require_once dirname(__DIR__, 2).'/Feature/Complaints/Matrix/MatrixDataset.php';
require_once dirname(__DIR__, 2).'/Feature/Complaints/Matrix/MatrixHelpers.php';

function b14Summary(array $u, string $who = 'DEP'): TestResponse
{
    cmxActingAs($u[$who]);

    return test()->getJson('/api/v1/complaint-access-logs/summary?per_page=100');
}

function b14Count(array $row): mixed
{
    return $row['entry_count'] ?? null;
}

function b14Last(array $row): mixed
{
    return $row['last_access_at'] ?? null;
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->travelTo('2026-11-12 10:00:00');
    $this->org = cmxOrg();
    $this->u = $this->org['users'];
    $this->a = cmxScenario($this->org, 'N', 'escalated');
    $this->travelTo('2026-11-20 09:30:00');
    $this->b = cmxScenario($this->org, 'C', 'disclosed');
    $this->against = cmxScenario($this->org, 'DF', 'open'); // the Deputy is a party
});

it('B1-4: one row per reference the Deputy\'s list shows; entry_count and last_access_at equal the list for that reference', function () {
    $r = b14Summary($this->u);
    expect($r->status())->toBe(200, 'B1-4: GET complaint-access-logs/summary answered '.$r->status());
    $rows = collect((array) $r->json('data'));

    cmxActingAs($this->u['DEP']);
    $list = collect((array) test()->getJson('/api/v1/complaint-access-logs?per_page=100')->assertOk()->json('data'));
    // G-19 delegation entries carry complaint_ref null: they are not complaints, so they have no summary row (lead, 2026-11-23).
    $refs = $list->pluck('complaint_ref')->filter(fn ($r): bool => is_string($r) && $r !== '')->unique()->sort()->values()->all();
    expect($rows->pluck('complaint_ref')->sort()->values()->all())->toBe($refs, 'B1-4: the summary references are not the list\'s references');

    $fail = [];
    foreach ($rows as $row) {
        $one = test()->getJson('/api/v1/complaint-access-logs?per_page=100&complaint_ref='.$row['complaint_ref'])->assertOk();
        $newest = collect((array) $one->json('data'))->pluck('occurred_at')->sort()->last();
        if (b14Count($row) !== $one->json('meta.total')) {
            $fail[] = "{$row['complaint_ref']}: entry_count ".json_encode(b14Count($row)).', the list has '.$one->json('meta.total');
        }
        if (! is_string(b14Last($row)) || strtotime((string) b14Last($row)) !== strtotime((string) $newest)) {
            $fail[] = "{$row['complaint_ref']}: last_access_at ".json_encode(b14Last($row)).", the list's newest is {$newest}";
        }
    }
    expect($fail)->toBe([], "B1-4:\n".implode("\n", $fail));
});

it('B1-4: no complaint data, no person and no per-user total in the summary; the Deputy\'s party complaint is absent', function () {
    $r = b14Summary($this->u);
    expect($r->status())->toBe(200, 'B1-4: answered '.$r->status());
    $body = (string) $r->getContent();
    $ref = app(ComplaintReference::class);
    $needles = [$this->a->id, $this->b->id, $this->against->id, (string) $this->a->number, (string) $this->b->number, $ref->of($this->against->id),
        'confidential', 'normal', 'channel', 'level'];
    foreach (['P', 'H1', 'X', 'CEO', 'SA'] as $k) {
        array_push($needles, $this->u[$k]->id, $this->u[$k]->name);
    }
    foreach (array_filter($needles) as $needle) {
        expect(str_contains($body, (string) $needle))->toBeFalse("B1-4: the summary reveals {$needle}");
    }
    foreach ((array) $r->json('data') as $row) {
        $keys = array_keys($row);
        sort($keys);
        expect($keys)->toBe(['complaint_ref', 'entry_count', 'last_access_at'], 'B1-4: a summary row has other fields: '.json_encode($keys));
    }
});

it('B1-4: only the Deputy CEO opens the summary (the oversight\'s audience); everyone else 403', function () {
    expect(b14Summary($this->u)->status())->toBe(200, 'B1-4: the Deputy cannot open the summary');
    foreach (['CEO', 'H1', 'SA', 'P', 'X'] as $who) {
        expect(b14Summary($this->u, $who)->status())->toBe(403, "B1-4: {$who} opened the summary");
    }
});
