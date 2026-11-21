<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Complaints\Actions\CloseComplaint;
use Modules\Complaints\Actions\Messages\PostComplaintMessage;
use Modules\Complaints\Actions\RaiseComplaintLevel;
use Modules\Complaints\Enums\ComplaintAccessAction;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\MessageAudience;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Models\ComplaintAccessLog;
use Modules\Complaints\Models\ComplaintMessage;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

require_once __DIR__.'/../Matrix/MatrixDataset.php';
require_once __DIR__.'/../Matrix/MatrixHelpers.php';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->travelTo('2026-11-22 10:00:00');
    $this->org = cmxOrg();
    $this->u = $this->org['users'];
    $this->complaint = cmxScenario($this->org, 'C', 'open'); // P → Administration & HR, the hr role (H1, A1, DIR)
});

it('lets the complainant and handlers talk; internal notes stay with the handlers', function () {
    $id = $this->complaint->id;

    cmxActingAs($this->u['P']);
    $this->postJson("/api/v1/complaints/{$id}/messages", ['body' => 'From the complainant'])
        ->assertCreated()
        ->assertJsonPath('data.audience', 'shared')
        ->assertJsonPath('data.author_role', 'complainant')
        ->assertJsonMissingPath('data.author_user_id');

    cmxActingAs($this->u['H1']);
    $this->postJson("/api/v1/complaints/{$id}/messages", ['body' => 'Reply', 'audience' => 'shared'])->assertCreated();
    $this->postJson("/api/v1/complaints/{$id}/messages", ['body' => 'Internal note', 'audience' => 'internal'])
        ->assertCreated()
        ->assertJsonPath('data.author_user_id', $this->u['H1']->id);

    // Handlers see all three, with the authors.
    $this->getJson("/api/v1/complaints/{$id}/messages")
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('data.2.body', 'Internal note')
        ->assertJsonPath('data.1.author_name', $this->u['H1']->name);

    // The complainant sees the shared ones only, and never the handler's identity.
    cmxActingAs($this->u['P']);
    $response = $this->getJson("/api/v1/complaints/{$id}/messages")->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonPath('data.1.author_role', 'handler');
    expect($response->json('data.1'))->not->toHaveKeys(['author_user_id', 'author_name'])
        ->and(json_encode($response->json()))->not->toContain('Internal note')
        ->and(json_encode($response->json()))->not->toContain($this->u['H1']->name);
});

it('stores message bodies encrypted', function () {
    cmxActingAs($this->u['P']);
    $this->postJson("/api/v1/complaints/{$this->complaint->id}/messages", ['body' => 'Very secret words'])->assertCreated();

    $raw = DB::table('complaint_messages')->value('body');
    expect($raw)->not->toContain('Very secret words')
        ->and(ComplaintMessage::query()->sole()->body)->toBe('Very secret words');
});

it('refuses internal notes from the complainant and any message after closing', function () {
    $id = $this->complaint->id;
    cmxActingAs($this->u['P']);
    $this->postJson("/api/v1/complaints/{$id}/messages", ['body' => 'x', 'audience' => 'internal'])
        ->assertUnprocessable()->assertJsonValidationErrors(['audience']);

    $closed = cmxScenario($this->org, 'C', 'closed');
    $this->postJson("/api/v1/complaints/{$closed->id}/messages", ['body' => 'too late'])
        ->assertUnprocessable()->assertJsonPath('errors.body.0', __('complaints.interaction.closed'));

    cmxActingAs($this->u['H1']);
    $this->postJson("/api/v1/complaints/{$closed->id}/messages", ['body' => 'too late'])->assertUnprocessable();
    // Reading stays possible after closing.
    $this->getJson("/api/v1/complaints/{$closed->id}/messages")->assertOk();
});

it('validates the body', function () {
    cmxActingAs($this->u['P']);
    $this->postJson("/api/v1/complaints/{$this->complaint->id}/messages", [])->assertUnprocessable()->assertJsonValidationErrors(['body']);
    $this->postJson("/api/v1/complaints/{$this->complaint->id}/messages", ['body' => str_repeat('a', 5_001)])
        ->assertUnprocessable()->assertJsonValidationErrors(['body']);
});

it('answers 404 before validation to everyone else, and 401 without a login', function (string $key) {
    cmxActingAs($this->u[$key]);
    $this->postJson("/api/v1/complaints/{$this->complaint->id}/messages", [])->assertNotFound();
    $this->getJson("/api/v1/complaints/{$this->complaint->id}/messages")->assertNotFound();
})->with(['accused colleague' => ['X'], 'manager' => ['M1'], 'ceo' => ['CEO'], 'system_admin' => ['SA'], 'deputy ceo' => ['DEP']]);

it('requires authentication and a uuid', function () {
    $this->getJson("/api/v1/complaints/{$this->complaint->id}/messages")->assertUnauthorized();
    cmxActingAs($this->u['P']);
    $this->getJson('/api/v1/complaints/not-a-uuid/messages')->assertNotFound();
    $this->getJson('/api/v1/complaints/'.Str::uuid7().'/messages')->assertNotFound();
});

it('logs every post and read in the complaint access log, never content', function () {
    $id = $this->complaint->id;
    cmxActingAs($this->u['P']);
    $this->postJson("/api/v1/complaints/{$id}/messages", ['body' => 'Logged words'])->assertCreated();
    $this->getJson("/api/v1/complaints/{$id}/messages")->assertOk();

    $logs = ComplaintAccessLog::query()->where('complaint_id', $id)->where('user_id', $this->u['P']->id)->get();
    expect($logs->pluck('action')->all())->toContain(ComplaintAccessAction::MessagePosted, ComplaintAccessAction::Viewed)
        ->and(json_encode($logs->pluck('meta')))->not->toContain('Logged words');
});

it('re-checks under the lock: a stale copy can\'t post after a concurrent close or raise', function () {
    $stale = cmxScenario($this->org, 'C', 'open');
    app(CloseComplaint::class)->handle($stale->replicate()->setRawAttributes($stale->getAttributes(), true), $this->u['A1'], 'Closed meanwhile');

    expect(fn () => app(PostComplaintMessage::class)
        ->handle($stale, $this->u['P'], ViewerRole::Complainant, MessageAudience::Shared, 'Late'))
        ->toThrow(ValidationException::class)
        ->and(ComplaintMessage::query()->count())->toBe(0);

    $raised = cmxScenario($this->org, 'C', 'open');
    $staleRaised = $raised->replicate()->setRawAttributes($raised->getAttributes(), true);
    app(RaiseComplaintLevel::class)->handle($raised, $this->u['P'], ComplaintLevel::VeryConfidential);

    expect(fn () => app(PostComplaintMessage::class)
        ->handle($staleRaised, $this->u['H1'], ViewerRole::Handler, MessageAudience::Internal, 'Too late'))
        ->toThrow(NotFoundHttpException::class)
        ->and(ComplaintMessage::query()->count())->toBe(0);
});
