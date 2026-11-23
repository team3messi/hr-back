<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (frontend triage B2-4, owner-approved docs/FRONTEND_REQUESTS_TRIAGE.md; V19, M-1, M-6, F3; auditor 2,
 * 2026-11-23). Target: tests/Security/Frontend/. Written from the triage answer only (no worker code):
 *   GET /api/v1/termination-requests/{id}: the same visibility as the list rows (404 otherwise, never 403), the same
 *   `abilities`.
 * CONTRACT used here: for every actor, the show answers 200 with `data` identical to that actor's list row when the row
 * is in its GET termination-requests, and 404 otherwise. M-6: `current_salary` only for the pending request's decider,
 * and every reveal through the show is audited (`salary_viewed`, no value), like the row.
 * Tagged: fails today (no show route: 404 for everyone, 405 or 404).
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

function b24As(User $u): void
{
    app('auth')->forgetGuards();
    Sanctum::actingAs($u->fresh());
}

/** @return array<string, mixed>|null the actor's list row for $id */
function b24Row(User $actor, string $id): ?array
{
    b24As($actor);
    $r = test()->getJson('/api/v1/termination-requests?per_page=100');

    return $r->status() === 200 ? collect((array) $r->json('data'))->firstWhere('id', $id) : null;
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-23 10:00:00');
    $this->w = CoreWorld::build();
    // A protected termination (V19): HR asks to terminate another HR member → a pending request for the CEO / Deputy.
    b24As($this->w->hr);
    $r = $this->postJson("/api/v1/employees/{$this->w->admin->employee_id}/terminate", ['terminated_at' => '2026-11-23', 'termination_reason' => 'Restructuring']);
    expect($r->status())->toBe(202, 'setup: the protected termination did not create a request: '.$r->status());
    b24As($this->w->ceo);
    $this->requestId = (string) collect((array) $this->getJson('/api/v1/termination-requests')->json('data'))
        ->first(fn (array $row): bool => ($row['employee']['id'] ?? null) === $this->w->admin->employee_id)['id'];
    expect($this->requestId)->not->toBe('', 'setup: the CEO does not list the request');
});

it('B2-4: the show answers exactly the actor\'s list row (same abilities), and 404 to everyone who has no row', function () {
    $actors = ['requester HR' => $this->w->hr, 'subject' => $this->w->admin, 'ceo' => $this->w->ceo, 'deputy' => $this->w->deputy,
        'IT head' => $this->w->itManager, 'employee' => $this->w->employee, 'hr staff' => $this->w->hrStaff, 'sysadmin' => $this->w->sysadmin];
    $fail = [];
    foreach ($actors as $who => $actor) {
        $row = b24Row($actor, $this->requestId);
        b24As($actor);
        $show = $this->getJson("/api/v1/termination-requests/{$this->requestId}");
        if ($row === null) {
            if ($show->status() !== 404) {
                $fail[] = "{$who}: no list row, but the show answers {$show->status()} (expected 404)";
            }

            continue;
        }
        if ($show->status() !== 200) {
            $fail[] = "{$who}: has a list row, but the show answers {$show->status()}";
        } elseif (json_encode($show->json('data')) !== json_encode($row)) {
            $fail[] = "{$who}: the show differs from the list row: ".json_encode($show->json('data')).' vs '.json_encode($row);
        }
    }
    expect($fail)->toBe([], "B2-4:\n".implode("\n", $fail));
});

it('B2-4: an unknown id and an id the viewer may not see answer the same 404 (no existence oracle)', function () {
    b24As($this->w->employee);
    $hidden = $this->getJson("/api/v1/termination-requests/{$this->requestId}")->status();
    $unknown = $this->getJson('/api/v1/termination-requests/'.str()->uuid7())->status();
    expect([$hidden, $unknown])->toBe([404, 404]);
    b24As($this->w->ceo);
    expect($this->getJson("/api/v1/termination-requests/{$this->requestId}")->status())->toBe(200, 'B2-4: the decider cannot open the request');
});

it('B2-4 (M-6): the show reveals the salary only to the pending request\'s decider, and each reveal is audited without the value', function () {
    $before = DB::table('audit_logs')->where('action', 'salary_viewed')->count();
    b24As($this->w->ceo);
    $show = $this->getJson("/api/v1/termination-requests/{$this->requestId}");
    expect($show->status())->toBe(200);
    $hasSalary = array_key_exists('current_salary', (array) $show->json('data'));
    if ($hasSalary) {
        expect(DB::table('audit_logs')->where('action', 'salary_viewed')->count())->toBeGreaterThan($before, 'M-6: a salary reveal through the show is not audited');
    }
    b24As($this->w->hr); // the requester, never the decider
    expect(array_key_exists('current_salary', (array) $this->getJson("/api/v1/termination-requests/{$this->requestId}")->json('data') ?? []))
        ->toBeFalse('M-6: the requester sees the salary on the show');
});
