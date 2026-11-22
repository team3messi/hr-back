<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Modules\Identity\Enums\Role;
use Modules\Requests\Models\AdministrativeNeed;
use Modules\Requests\Models\FaultReport;

require_once dirname(__DIR__).'/Leave/Support/helpers.php';

/*
 * F2: GET requests/feed, beyond the auditor's specs in tests/Security/Workflow/F2F4F5FeedAttendanceContractsTest.php.
 */
beforeEach(function () {
    lvSetup();
    $this->travelTo('2026-11-19 10:00:00');
    $this->t = lvTeam();
});

it('pages newest first with meta.next_cursor and no totals, and refuses a malformed cursor', function () {
    foreach (['2026-11-02', '2026-11-03', '2026-11-04'] as $i => $day) {
        $this->travelTo("2026-11-1{$i} 09:00:00");
        lvRequest($this->t['employee'], lvType('annual'), [$day]);
    }
    $this->travelTo('2026-11-19 10:00:00');
    Sanctum::actingAs($this->t['user']);

    $first = $this->getJson('/api/v1/requests/feed?scope=mine&per_page=2')->assertOk();
    $cursor = $first->json('meta.next_cursor');
    $second = $this->getJson("/api/v1/requests/feed?scope=mine&per_page=2&cursor={$cursor}")->assertOk();

    expect($first->json('data'))->toHaveCount(2)->and($second->json('data'))->toHaveCount(1)
        ->and($first->json('data.0.submitted_at') >= $first->json('data.1.submitted_at'))->toBeTrue()
        ->and(array_keys((array) $first->json('meta')))->not->toContain('total')
        ->and($first->json('data.0'))->toHaveKeys(['type', 'id', 'employee', 'status', 'submitted_at', 'leave_type', 'abilities'])
        ->and(array_keys((array) $first->json('data.0.abilities')))->toBe(['decide', 'withdraw', 'cancel'])
        ->and($first->json('data.0.abilities.decide'))->toBeFalse();

    $bad = rtrim(strtr(base64_encode((string) json_encode(['submitted_at' => '2026-02-31 10:00:00', 'id' => 'x', '_pointsToNextItems' => true])), '+/', '-_'), '=');
    $this->getJson("/api/v1/requests/feed?scope=mine&cursor={$bad}")->assertUnprocessable()->assertJsonValidationErrors('cursor');
    $this->getJson('/api/v1/requests/feed?scope=everyone')->assertUnprocessable()->assertJsonValidationErrors('scope');
});

it('filters by type and employee only inside the scope, and carries the type\'s own withdraw flag', function () {
    $need = AdministrativeNeed::factory()->create(['employee_id' => $this->t['employee']->id]);
    FaultReport::factory()->forReporter($this->t['employee'])->create();
    Sanctum::actingAs($this->t['user']);

    $this->postJson('/api/v1/administrative-needs', ['title' => 'Chair', 'description' => 'Broken chair'])->assertCreated();
    $rows = collect($this->getJson('/api/v1/requests/feed?scope=mine&type=administrative_need')->assertOk()->json('data'));

    expect($rows->pluck('type')->unique()->all())->toBe(['administrative_need'])
        ->and($rows->pluck('id'))->toContain($need->id)
        ->and($rows->firstWhere('id', '!=', $need->id)['abilities']['withdraw'] ?? null)->toBeTrue();

    Sanctum::actingAs($this->t['managerUser']);
    $team = collect($this->getJson("/api/v1/requests/feed?scope=team&employee_id={$this->t['employee']->id}")->assertOk()->json('data'));
    expect($team->pluck('type')->unique()->sort()->values()->all())->toBe(['administrative_need', 'fault_report'])
        ->and($team->pluck('abilities.withdraw')->unique()->all())->toBe([false]);
});

it('marks a row decide=true when an approval step awaits the viewer', function () {
    Sanctum::actingAs($this->t['user']);
    $id = $this->postJson('/api/v1/leave-requests', ['leave_type_id' => lvType('annual')->id, 'starts_on' => '2026-11-25', 'ends_on' => '2026-11-25'])->assertCreated()->json('data.id');

    Sanctum::actingAs($this->t['managerUser']);
    $row = collect($this->getJson('/api/v1/requests/feed?scope=awaiting_me')->assertOk()->json('data'))->firstWhere('id', $id);

    expect($row['abilities']['decide'] ?? null)->toBeTrue()->and($row['type'])->toBe('leave_request');
});

it('M-9: a CEO who heads a department gets that subtree in team, never the company-wide part', function () {
    $ceo = tap($this->t['managerUser'])->assignRole(Role::Ceo->value);
    $mine = lvRequest($this->t['employee'], lvType('annual'), ['2026-11-10']);
    $other = lvTeam();
    $foreign = lvRequest($other['employee'], lvType('annual'), ['2026-11-11']);
    Sanctum::actingAs($ceo);

    $ids = collect($this->getJson('/api/v1/requests/feed?scope=team')->assertOk()->json('data'))->pluck('id');
    expect($ids)->toContain($mine->id)->not->toContain($foreign->id);
});
