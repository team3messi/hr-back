<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Modules\Complaints\Actions\CloseComplaint;
use Modules\Complaints\Models\ComplaintAccessLog;
use Modules\Identity\Models\User;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
});

function complaintBody(array $accused, string $level = 'normal'): array
{
    return ['level' => $level, 'accused' => $accused, 'subject' => 'Noise', 'description' => 'Every day'];
}

it('files a complaint through the API, with the forced level and a role label for the handler', function () {
    Sanctum::actingAs($this->w->employee);

    $this->postJson('/api/v1/complaints', complaintBody([['type' => 'employee', 'id' => $this->w->itManager->employee_id]]))
        ->assertCreated()
        ->assertJsonPath('data.viewer_role', 'complainant')
        ->assertJsonPath('data.level', 'confidential')
        ->assertJsonPath('data.handled_by', 'Administration & HR')
        ->assertJsonPath('data.subject', 'Noise')
        ->assertJsonMissingPath('data.handler')
        ->assertJsonMissingPath('data.complainant');
});

it('previews the forced level and lists accused options', function () {
    Sanctum::actingAs($this->w->employee);

    $this->postJson('/api/v1/complaints/level-preview', ['accused' => [['type' => 'employee', 'id' => $this->w->hr->employee_id]]])
        ->assertOk()->assertJsonPath('data.minimum_level', 'very_confidential');

    $this->getJson('/api/v1/complaints/accused-options?search='.urlencode($this->w->colleague->employee->employee_number))
        ->assertOk()
        ->assertJsonPath('data.employees.0.id', $this->w->colleague->employee_id)
        ->assertJsonMissingPath('data.employees.0.email');
});

it('validates the filing (authorization first)', function (array $body, string $error) {
    Sanctum::actingAs($this->w->employee);

    $this->postJson('/api/v1/complaints', $body)->assertUnprocessable()->assertJsonValidationErrors($error);
})->with([
    'no accused' => [['level' => 'normal', 'accused' => [], 'subject' => 's', 'description' => 'd'], 'accused'],
    'owner level chosen' => [['level' => 'owner', 'accused' => [['type' => 'department', 'id' => '019a0000-0000-7000-8000-000000000000']], 'subject' => 's', 'description' => 'd'], 'level'],
    'bad type' => [['level' => 'normal', 'accused' => [['type' => 'robot', 'id' => '019a0000-0000-7000-8000-000000000000']], 'subject' => 's', 'description' => 'd'], 'accused.0.type'],
    'missing subject' => [['level' => 'normal', 'accused' => [['type' => 'department', 'id' => '019a0000-0000-7000-8000-000000000000']], 'description' => 'd'], 'subject'],
]);

it('refuses filing to accounts without an employee record (403, before validation)', function (string $who) {
    Sanctum::actingAs($this->w->{$who});

    $this->postJson('/api/v1/complaints', [])->assertForbidden();
    $this->getJson('/api/v1/complaints/accused-options')->assertForbidden();
})->with(['owner', 'auditor', 'sysadmin']);

it('shows each viewer only what their role allows, and 404 to everyone else', function () {
    $c = CoreWorld::file($this->w->employee, [$this->w->colleague]); // N → IT manager

    Sanctum::actingAs($this->w->itManager);
    $this->getJson("/api/v1/complaints/{$c->id}")->assertOk()
        ->assertJsonPath('data.viewer_role', 'handler')
        ->assertJsonPath('data.complainant.id', $this->w->employee->employee_id)
        ->assertJsonPath('data.accused.0.forced_level', 'normal');

    Sanctum::actingAs($this->w->employee);
    $this->getJson("/api/v1/complaints/{$c->id}")->assertOk()->assertJsonPath('data.viewer_role', 'complainant')
        ->assertJsonMissingPath('data.complainant')->assertJsonMissingPath('data.accused.0.forced_level');

    foreach (['colleague', 'hr', 'admin', 'ceo', 'owner', 'deputy', 'auditor', 'sysadmin', 'gmManager'] as $who) {
        Sanctum::actingAs($this->w->{$who});
        $this->getJson("/api/v1/complaints/{$c->id}")->assertNotFound();
    }

    expect(ComplaintAccessLog::query()->where('complaint_id', $c->id)->where('action', 'viewed')->count())->toBe(2);
});

it('lists only what the viewer may see: mine, handling and all', function () {
    $mine = CoreWorld::file($this->w->employee, [$this->w->colleague]);
    $confidential = CoreWorld::file($this->w->employee, [$this->w->itManager]);
    $vc = CoreWorld::file($this->w->colleague, [$this->w->hr]);

    $ids = function (User $as, string $query = ''): array {
        Sanctum::actingAs($as);

        return collect($this->getJson('/api/v1/complaints'.$query)->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
    };

    expect($ids($this->w->employee, '?scope=mine'))->toEqualCanonicalizing([$mine->id, $confidential->id])
        ->and($ids($this->w->employee, '?scope=handling'))->toBe([])
        ->and($ids($this->w->itManager))->toBe([$mine->id])                            // never the CF where they are accused
        ->and($ids($this->w->admin, '?scope=handling'))->toBe([$confidential->id])     // never VC
        ->and($ids($this->w->ceo))->toBe([$vc->id])                                   // never N / CF
        ->and($ids($this->w->hr))->toBe([$confidential->id])                          // accused in VC: excluded
        ->and($ids($this->w->colleague, '?scope=mine'))->toBe([$vc->id])              // accused in $mine: excluded
        ->and($ids($this->w->sysadmin))->toBe([])
        ->and($ids($this->w->auditor))->toBe([])
        ->and($ids($this->w->deputy))->toBe([]);
});

it('runs the handling actions through the API with authorization before validation', function () {
    $c = CoreWorld::file($this->w->employee, [$this->w->colleague]);

    Sanctum::actingAs($this->w->hr);                      // can't see it
    $this->postJson("/api/v1/complaints/{$c->id}/close", [])->assertNotFound();

    Sanctum::actingAs($this->w->employee);                // complainant: not a handler
    $this->postJson("/api/v1/complaints/{$c->id}/close", [])->assertForbidden();

    Sanctum::actingAs($this->w->itManager);
    $this->postJson("/api/v1/complaints/{$c->id}/take")->assertOk()->assertJsonPath('data.status', 'in_progress');
    $this->postJson("/api/v1/complaints/{$c->id}/close", [])->assertUnprocessable()->assertJsonValidationErrors('closing_note');
    $this->postJson("/api/v1/complaints/{$c->id}/close", ['closing_note' => 'Solved', 'disclose_to' => [$this->w->colleague->employee_id]])
        ->assertOk()->assertJsonPath('data.status', 'closed');

    Sanctum::actingAs($this->w->colleague);               // accused, disclosed: status + closing note only
    $this->getJson("/api/v1/complaints/{$c->id}")->assertOk()
        ->assertJsonPath('data.viewer_role', 'disclosed')
        ->assertJsonPath('data.closing_note', 'Solved')
        ->assertJsonMissingPath('data.subject')
        ->assertJsonMissingPath('data.description')
        ->assertJsonMissingPath('data.complainant');
});

it('lets the complainant raise and the manager forward through the API', function () {
    $c = CoreWorld::file($this->w->employee, [$this->w->colleague]);

    Sanctum::actingAs($this->w->itManager);
    $this->postJson("/api/v1/complaints/{$c->id}/forward")->assertOk();
    $this->getJson("/api/v1/complaints/{$c->id}")->assertNotFound();

    Sanctum::actingAs($this->w->employee);
    $this->postJson("/api/v1/complaints/{$c->id}/raise", ['level' => 'normal'])->assertUnprocessable()->assertJsonValidationErrors('level');
    $this->postJson("/api/v1/complaints/{$c->id}/raise", ['level' => 'very_confidential'])->assertOk()
        ->assertJsonPath('data.level', 'very_confidential')->assertJsonPath('data.handled_by', 'CEO');

    Sanctum::actingAs($this->w->hr);
    $this->getJson("/api/v1/complaints/{$c->id}")->assertNotFound();
});

it('lets the complainant read, but never change, a closed complaint', function () {
    $c = CoreWorld::file($this->w->employee, [$this->w->colleague]);
    app(CloseComplaint::class)->handle($c, $this->w->itManager, 'Closed note');

    Sanctum::actingAs($this->w->employee);
    $this->getJson("/api/v1/complaints/{$c->id}")->assertOk()->assertJsonPath('data.closing_note', 'Closed note');
    $this->postJson("/api/v1/complaints/{$c->id}/raise", ['level' => 'confidential'])->assertUnprocessable();
});

it('requires authentication and answers 404 for unknown ids', function () {
    $this->getJson('/api/v1/complaints')->assertUnauthorized();

    Sanctum::actingAs($this->w->employee);
    $this->getJson('/api/v1/complaints/019a0000-0000-7000-8000-000000000000')->assertNotFound();
    $this->postJson('/api/v1/complaints/019a0000-0000-7000-8000-000000000000/raise', ['level' => 'confidential'])->assertNotFound();
});
