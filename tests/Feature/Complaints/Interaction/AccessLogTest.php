<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Modules\Complaints\Enums\ComplaintAccessAction;
use Modules\Complaints\Models\ComplaintAccessLog;

require_once __DIR__.'/../Matrix/MatrixDataset.php';
require_once __DIR__.'/../Matrix/MatrixHelpers.php';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->travelTo('2026-11-22 10:00:00');
    $this->org = cmxOrg();
    $this->u = $this->org['users'];
});

it('shows a complaint\'s access log to its current handlers, newest first, metadata only, and logs the read', function () {
    $complaint = cmxScenario($this->org, 'C', 'open');
    cmxActingAs($this->u['P']);
    $this->postJson("/api/v1/complaints/{$complaint->id}/messages", ['body' => 'Secret words'])->assertCreated();

    cmxActingAs($this->u['H1']);
    $response = $this->getJson("/api/v1/complaints/{$complaint->id}/access-log")
        ->assertOk()
        ->assertJsonStructure(['data' => [['id', 'complaint_id', 'user_id', 'user_name', 'action', 'meta', 'ip_address', 'occurred_at']]]);

    expect(json_encode($response->json()))->not->toContain('Secret words')
        ->and(collect($response->json('data'))->pluck('action'))->toContain('message_posted')
        ->and(ComplaintAccessLog::query()->where('action', ComplaintAccessAction::AccessLogViewed)->where('user_id', $this->u['H1']->id)->exists())->toBeTrue();
});

it('never shows the access log to the complainant or a disclosed person', function () {
    $complaint = cmxScenario($this->org, 'C', 'disclosed');

    foreach (['P', 'X'] as $key) {
        cmxActingAs($this->u[$key]);
        $this->getJson("/api/v1/complaints/{$complaint->id}/access-log")->assertNotFound();
    }
});

it('gives the owner metadata oversight of every complaint, and nobody else', function () {
    $vc = cmxScenario($this->org, 'VC', 'open');
    $n = cmxScenario($this->org, 'N', 'open');

    cmxActingAs($this->u['OWN']);
    $this->getJson("/api/v1/complaints/{$vc->id}/access-log")->assertOk();
    $this->getJson("/api/v1/complaints/{$vc->id}")->assertNotFound(); // metadata only, never the complaint itself
    $this->getJson('/api/v1/complaint-access-logs?per_page=100')->assertOk()
        ->assertJsonPath('meta.total', ComplaintAccessLog::query()->count());
    $this->getJson("/api/v1/complaint-access-logs?complaint_id={$n->id}")->assertOk()
        ->assertJsonPath('data.0.complaint_id', $n->id);

    foreach (['CEO', 'A1', 'SA', 'AU', 'P'] as $key) {
        cmxActingAs($this->u[$key]);
        $this->getJson('/api/v1/complaint-access-logs')->assertForbidden();
    }
});

it('validates the oversight filters and requires authentication', function () {
    $this->getJson('/api/v1/complaint-access-logs')->assertUnauthorized();
    cmxActingAs($this->u['OWN']);
    $this->getJson('/api/v1/complaint-access-logs?complaint_id=nope&per_page=101')->assertUnprocessable()
        ->assertJsonValidationErrors(['complaint_id', 'per_page']);
});

it('hides the complainant and the disclosed people from the owner\'s oversight (CP1), but not from handlers', function () {
    $complaint = cmxScenario($this->org, 'C', 'disclosed'); // P filed; X (accused) was disclosed to
    cmxActingAs($this->u['X']);
    $this->getJson("/api/v1/complaints/{$complaint->id}")->assertOk(); // the disclosed accused reads the outcome
    cmxActingAs($this->u['P']);
    $this->getJson("/api/v1/complaints/{$complaint->id}")->assertOk();

    foreach (["/api/v1/complaints/{$complaint->id}/access-log?per_page=100", "/api/v1/complaint-access-logs?complaint_id={$complaint->id}&per_page=100"] as $url) {
        cmxActingAs($this->u['OWN']);
        $entries = collect($this->getJson($url)->assertOk()->json('data'));
        $body = json_encode($entries);

        expect($body)->not->toContain($this->u['P']->id)
            ->and($body)->not->toContain($this->u['P']->name)
            ->and($body)->not->toContain($this->u['X']->id)
            ->and($body)->not->toContain($this->u['X']->name)
            ->and($body)->not->toContain((string) $this->u['X']->employee_id)
            ->and($entries->where('action', 'filed')->first()['actor'])->toBe('complainant')
            ->and($entries->where('actor', 'disclosed')->isNotEmpty())->toBeTrue()
            ->and($entries->where('action', 'disclosed')->first()['meta'])->toBe(['employee_count' => 1])
            ->and($entries->pluck('meta')->filter(fn ($meta) => isset($meta['as']))->all())->toBe([]);
    }

    // A current handler keeps the full detail.
    cmxActingAs($this->u['H1']);
    $entries = collect($this->getJson("/api/v1/complaints/{$complaint->id}/access-log?per_page=100")->assertOk()->json('data'));
    expect($entries->where('action', 'filed')->first())->toMatchArray(['actor' => 'user', 'user_id' => $this->u['P']->id])
        ->and($entries->where('action', 'disclosed')->first()['meta']['employee_ids'])->toBe([(string) $this->u['X']->employee_id]);
});

it('shows the owner full detail on the complaints the owner handles (owner channel)', function () {
    $complaint = cmxScenario($this->org, 'OW', 'open');
    cmxActingAs($this->u['OWN']);

    $entries = collect($this->getJson("/api/v1/complaints/{$complaint->id}/access-log")->assertOk()->json('data'));
    expect($entries->where('action', 'filed')->first())->toMatchArray(['actor' => 'user', 'user_id' => $this->u['P']->id]);
});
