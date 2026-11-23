<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC (Low). Target: tests/Security/Letters/. G-32 (Low): a warning case about the Deputy
 * CEO is decided by the CEO (owner decision, LetterAccess::ceoDecidesFor), but ListWarnings only gives the full list to
 * warnings.manage / warnings.decide holders, so GET /warnings never shows the CEO the cases waiting for them; they can
 * only open one from the notification. A missed notification leaves the case waiting forever (renewals list correctly).
 * SAFE behaviour: GET /warnings for the CEO includes every case the CEO decides (cases about the Deputy CEO, from
 * "proposed" on), and still no other case (ordinary cases, decided by the Deputy, stay out of the CEO's list: guard).
 * Contract note: the list is unfiltered (no status filter needed); minimal assertion = the id is in data[].id.
 * Tagged test FAILS today: the CEO's list is empty.
 */

use Illuminate\Support\Facades\DB;

require_once dirname(__DIR__, 2).'/Feature/Letters/LetterHelpers.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-21 09:00:00');
    $this->u = ltrOrg();
});

/** A case about $subject, recorded by HR and proposed after the response window. */
function g32ProposedAbout(array $u, string $subject): string
{
    ltrAs($u['H']);
    $id = test()->postJson('/api/v1/warnings', ['employee_id' => $u[$subject]->employee_id, 'incident_date' => '2026-11-20', 'description' => 'Incident'])
        ->assertCreated()->json('data.id');
    test()->travelTo('2026-11-26 08:00:00');
    ltrAs($u['H']);
    test()->postJson("/api/v1/warnings/{$id}/propose", ['level' => 'warning', 'proposal_text' => 'x'])->assertOk();
    test()->travelTo('2026-11-21 09:00:00');

    return $id;
}

function g32CeoListIds($test, array $u): array
{
    ltrAs($u['C']);

    return array_column($test->getJson('/api/v1/warnings')->assertOk()->json('data'), 'id');
}

it('G-32: the CEO lists the case about the Deputy CEO that they must decide', function () {
    $id = g32ProposedAbout($this->u, 'A');

    expect(g32CeoListIds($this, $this->u))->toContain($id);
});

it('G-32 guard: the CEO opens the case about the Deputy, and never lists an ordinary case', function () {
    $aboutDeputy = g32ProposedAbout($this->u, 'A');
    $ordinary = g32ProposedAbout($this->u, 'E');

    ltrAs($this->u['C']);
    $this->getJson("/api/v1/warnings/{$aboutDeputy}")->assertOk();
    expect(g32CeoListIds($this, $this->u))->not->toContain($ordinary);
});

/*
 * The project's clarification: the CEO's list == the set the CEO may open (warningFull: every status of the cases about
 * the Deputy, or recommended by the Deputy), not only "proposed" on. The security review agrees: list == show, both ways.
 */
it('G-32: the CEO\'s warning list is exactly the set of cases the CEO may open (any status)', function () {
    ltrAs($this->u['H']);
    $recorded = $this->postJson('/api/v1/warnings', ['employee_id' => $this->u['A']->employee_id, 'incident_date' => '2026-11-20', 'description' => 'Recorded only'])
        ->assertCreated()->json('data.id');
    $proposed = g32ProposedAbout($this->u, 'A');
    $ordinary = g32ProposedAbout($this->u, 'E');

    $listed = g32CeoListIds($this, $this->u);
    ltrAs($this->u['C']);
    foreach ([$recorded, $proposed, $ordinary] as $id) {
        $opens = $this->getJson("/api/v1/warnings/{$id}")->status() === 200;
        expect(in_array($id, $listed, true))->toBe($opens, "G-32: list ≠ show for case {$id}");
    }
    expect($listed)->toContain($recorded)->toContain($proposed);
});
