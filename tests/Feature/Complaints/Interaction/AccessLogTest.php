<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Modules\Complaints\Actions\RaiseComplaintLevel;
use Modules\Complaints\Enums\ComplaintAccessAction;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Models\ComplaintAccessLog;
use Modules\Complaints\Services\ComplaintReference;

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
        ->assertJsonStructure(['data' => [['id', 'complaint_id', 'complaint_ref', 'user_id', 'user_name', 'action', 'meta', 'ip_address', 'occurred_at']]]);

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

it('gives the Deputy CEO metadata oversight of every complaint through opaque references, and nobody else', function () {
    $vc = cmxScenario($this->org, 'VC', 'open');
    $n = cmxScenario($this->org, 'N', 'open');
    $refs = app(ComplaintReference::class);

    cmxActingAs($this->u['DEP']);
    $this->getJson("/api/v1/complaints/{$vc->id}/access-log")->assertNotFound(); // never by complaint id
    $this->getJson("/api/v1/complaints/{$vc->id}")->assertNotFound();           // metadata only, never the complaint
    $all = $this->getJson('/api/v1/complaint-access-logs?per_page=100')->assertOk()
        ->assertJsonPath('meta.total', ComplaintAccessLog::query()->count());
    expect($all->getContent())->not->toContain($vc->id)->not->toContain($n->id)->not->toContain($vc->number)->not->toContain($n->number);

    $one = collect($this->getJson('/api/v1/complaint-access-logs?complaint_ref='.$refs->of($n->id))->assertOk()->json('data'));
    expect($one)->not->toBeEmpty()
        ->and($one->pluck('complaint_ref')->unique()->all())->toBe([$refs->of($n->id)])
        ->and($one->pluck('complaint_id')->filter()->all())->toBe([]);

    foreach (['CEO', 'A1', 'H1', 'SA', 'P'] as $key) {
        cmxActingAs($this->u[$key]);
        $this->getJson('/api/v1/complaint-access-logs')->assertForbidden();
    }
});

it('answers an unknown reference, a complaint id and a real reference without entries the same way', function () {
    $complaint = cmxScenario($this->org, 'N', 'open');
    cmxActingAs($this->u['DEP']);

    foreach ([$complaint->id, '019a0000-0000-7000-8000-000000000000', str_repeat('a', 32)] as $probe) {
        $this->getJson("/api/v1/complaint-access-logs?complaint_ref={$probe}")->assertOk()->assertJsonCount(0, 'data');
    }

    // complaint_id is not a filter any more: ignored, so it confirms nothing either.
    $this->getJson("/api/v1/complaint-access-logs?complaint_id={$complaint->id}")->assertOk()
        ->assertJsonPath('meta.total', ComplaintAccessLog::query()->count());
});

it('keeps the reference opaque: stable per complaint, unrelated to the id order or time', function () {
    $refs = app(ComplaintReference::class);
    $a = cmxScenario($this->org, 'N', 'open');
    $b = cmxScenario($this->org, 'N', 'open');

    expect($refs->of($a->id))->toBe($refs->of($a->id))
        ->and($refs->of($a->id))->toMatch('/^[0-9a-f]{32}$/')
        ->and($refs->of($a->id))->not->toBe($refs->of($b->id))
        ->and($refs->of($a->id))->not->toContain(substr(str_replace('-', '', $a->id), 0, 8))
        ->and($refs->resolve($refs->of($b->id)))->toBe($b->id)
        ->and($refs->resolve(str_repeat('0', 32)))->toBeNull();
});

it('validates the oversight filters and requires authentication', function () {
    $this->getJson('/api/v1/complaint-access-logs')->assertUnauthorized();
    cmxActingAs($this->u['DEP']);
    $this->getJson('/api/v1/complaint-access-logs?complaint_ref='.str_repeat('x', 65).'&per_page=101')->assertUnprocessable()
        ->assertJsonValidationErrors(['complaint_ref', 'per_page']);
});

it('masks the complaint, its level and its people in the Deputy CEO\'s oversight (CP1, V15), but not for handlers', function () {
    $complaint = cmxScenario($this->org, 'C', 'disclosed'); // P filed; X (accused) was disclosed to
    cmxActingAs($this->u['X']);
    $this->getJson("/api/v1/complaints/{$complaint->id}")->assertOk(); // the disclosed accused reads the outcome
    cmxActingAs($this->u['P']);
    $this->getJson("/api/v1/complaints/{$complaint->id}")->assertOk();

    cmxActingAs($this->u['DEP']);
    $entries = collect($this->getJson('/api/v1/complaint-access-logs?per_page=100&complaint_ref='.app(ComplaintReference::class)->of($complaint->id))->assertOk()->json('data'));
    $body = json_encode($entries);

    expect($entries)->not->toBeEmpty()
        ->and($body)->not->toContain($complaint->id)
        ->and($body)->not->toContain($complaint->number)
        ->and($body)->not->toContain($this->u['P']->id)
        ->and($body)->not->toContain($this->u['P']->name)
        ->and($body)->not->toContain($this->u['X']->id)
        ->and($body)->not->toContain($this->u['X']->name)
        ->and($body)->not->toContain((string) $this->u['X']->employee_id)
        ->and($body)->not->toContain('confidential')
        ->and($entries->where('actor', 'complainant')->pluck('action')->unique()->values()->all())->toEqualCanonicalizing(['updated', 'viewed'])
        ->and($entries->where('actor', 'disclosed')->isNotEmpty())->toBeTrue()
        ->and($entries->pluck('meta')->filter(fn ($meta) => $meta !== [])->all())->toBe([]);

    // A current handler keeps the full detail.
    cmxActingAs($this->u['H1']);
    $entries = collect($this->getJson("/api/v1/complaints/{$complaint->id}/access-log?per_page=100")->assertOk()->json('data'));
    expect($entries->where('action', 'filed')->first())->toMatchArray(['actor' => 'user', 'user_id' => $this->u['P']->id, 'complaint_id' => $complaint->id])
        ->and($entries->where('action', 'disclosed')->first()['meta']['employee_ids'])->toBe([(string) $this->u['X']->employee_id]);
});

it('masks an accused person acting on the complaint (e.g. after a disclosure) as "accused" or "disclosed"', function () {
    $complaint = cmxScenario($this->org, 'C', 'disclosed');
    cmxActingAs($this->u['X']);
    $this->getJson("/api/v1/complaints/{$complaint->id}")->assertOk();

    cmxActingAs($this->u['DEP']);
    $entries = collect($this->getJson('/api/v1/complaint-access-logs?per_page=100')->assertOk()->json('data'));
    expect($entries->whereIn('actor', ['accused', 'disclosed'])->pluck('user_id')->filter()->all())->toBe([]);
});

it('shows the Deputy CEO full detail on the complaints they handle (against the CEO), and nothing where they are accused', function () {
    $handled = cmxScenario($this->org, 'CA', 'open');
    $against = cmxScenario($this->org, 'DF', 'open');
    cmxActingAs($this->u['DEP']);

    $entries = collect($this->getJson("/api/v1/complaints/{$handled->id}/access-log")->assertOk()->json('data'));
    expect($entries->where('action', 'filed')->first())->toMatchArray(['actor' => 'user', 'user_id' => $this->u['P']->id, 'complaint_id' => $handled->id]);

    $this->getJson("/api/v1/complaints/{$against->id}/access-log")->assertNotFound();
    $oversight = $this->getJson('/api/v1/complaint-access-logs?per_page=100')->assertOk();
    expect($oversight->getContent())->not->toContain(app(ComplaintReference::class)->of($against->id))
        ->and($oversight->getContent())->not->toContain($against->id);
    $this->getJson('/api/v1/complaint-access-logs?complaint_ref='.app(ComplaintReference::class)->of($against->id))->assertOk()->assertJsonCount(0, 'data');
});

it('shows the Deputy CEO only "viewed" / "updated" for complaints they don\'t handle; handlers keep the real actions', function () {
    $escalated = cmxScenario($this->org, 'N', 'escalated');                // filed, viewed, escalated…
    $forwarded = cmxScenario($this->org, 'N', 'forwarded');                // …forwarded
    $raised = cmxScenario($this->org, 'C', 'open');
    app(RaiseComplaintLevel::class)->handle($raised, $this->u['P'], ComplaintLevel::VeryConfidential);
    $closed = cmxScenario($this->org, 'C', 'disclosed');                    // taken / closed / disclosed
    cmxActingAs($this->u['H1']);
    $this->getJson("/api/v1/complaints/{$closed->id}/attachments")->assertOk(); // a read: attachments_listed

    $real = ComplaintAccessLog::query()->pluck('action')->map(fn ($a) => $a->value)->unique()->values()->all();
    expect($real)->toContain('escalated', 'forwarded', 'level_raised', 'closed', 'disclosed', 'filed', 'attachments_listed');

    cmxActingAs($this->u['DEP']);
    $all = collect($this->getJson('/api/v1/complaint-access-logs?per_page=100')->assertOk()->json('data'));
    // G-19: the fixture's CEO delegation is logged too; it belongs to no complaint and keeps its real action.
    expect($all->whereNull('complaint_ref')->pluck('action')->unique()->values()->all())->toBe(['delegation_granted']);
    $rows = $all->whereNotNull('complaint_ref')->values();
    expect($rows->pluck('action')->unique()->sort()->values()->all())->toBe(['updated', 'viewed']);

    foreach ($rows as $row) {
        $entry = ComplaintAccessLog::query()->findOrFail($row['id']);
        expect($row['action'])->toBe($entry->action->isRead() ? 'viewed' : 'updated', $entry->action->value);
    }

    // The CEO-accused complaint the Deputy CEO handles keeps its real action names.
    $handled = cmxScenario($this->org, 'CA', 'open');
    $own = collect($this->getJson('/api/v1/complaint-access-logs?per_page=100&complaint_ref='.app(ComplaintReference::class)->of($handled->id))->assertOk()->json('data'));
    expect($own->pluck('action'))->toContain('filed');

    cmxActingAs($this->u['H1']);
    expect(collect($this->getJson("/api/v1/complaints/{$closed->id}/access-log?per_page=100")->assertOk()->json('data'))->pluck('action'))
        ->toContain('closed', 'disclosed', 'filed');
});

it('classifies every access action as a read or a write', function () {
    $reads = array_values(array_filter(ComplaintAccessAction::cases(), fn ($a) => $a->isRead()));

    expect(array_map(fn ($a) => $a->value, $reads))->toEqualCanonicalizing(['viewed', 'listed', 'attachment_downloaded', 'attachments_listed', 'access_log_viewed'])
        ->and(ComplaintAccessAction::Escalated->oversightCategory())->toBe('updated')
        ->and(ComplaintAccessAction::Listed->oversightCategory())->toBe('viewed');
});

it('shows handlers at that moment as "assigned_handler" in the Deputy CEO\'s oversight, and names everyone else with their role (owner #2)', function () {
    $vc = cmxScenario($this->org, 'VC', 'open'); // CEO + the CEO delegate CD
    cmxActingAs($this->u['CEO']);
    $this->getJson("/api/v1/complaints/{$vc->id}")->assertOk();
    cmxActingAs($this->u['CD']);
    $this->getJson("/api/v1/complaints/{$vc->id}")->assertOk();

    $n = cmxScenario($this->org, 'N', 'open'); // the department head M1
    cmxActingAs($this->u['M1']);
    $this->getJson("/api/v1/complaints/{$n->id}")->assertOk();

    cmxActingAs($this->u['DEP']);
    // Complaint entries only (G-19 delegation entries name the CEO who granted, as approved, and belong to no complaint).
    $rows = collect($this->getJson('/api/v1/complaint-access-logs?per_page=100')->assertOk()->json('data'))->whereNotNull('complaint_ref')->values();
    $body = json_encode($rows);

    expect($body)->not->toContain($this->u['CEO']->id)->not->toContain($this->u['CEO']->name)
        ->not->toContain($this->u['M1']->id)->not->toContain($this->u['M1']->name);

    $handlerRows = $rows->where('actor', 'assigned_handler');
    expect($handlerRows)->not->toBeEmpty()
        ->and($handlerRows->pluck('user_id')->filter()->all())->toBe([])
        ->and($handlerRows->pluck('user_name')->filter()->all())->toBe([])
        ->and($handlerRows->pluck('user_role')->filter()->all())->toBe([])
        ->and($handlerRows->pluck('ip_address')->filter()->all())->toBe([]);

    // The CEO delegate is not an assigned handler: named, with their role.
    $delegateRows = $rows->where('user_id', $this->u['CD']->id);
    expect($delegateRows)->not->toBeEmpty()
        ->and($delegateRows->first())->toMatchArray(['actor' => 'user', 'user_name' => $this->u['CD']->name, 'user_role' => 'employee']);
});

it('decides "assigned handler" from what the row recorded at the time, even after the handler lost access', function () {
    $complaint = cmxScenario($this->org, 'C', 'open');
    cmxActingAs($this->u['H1']);
    $this->getJson("/api/v1/complaints/{$complaint->id}")->assertOk();

    app(RaiseComplaintLevel::class)->handle($complaint->refresh(), $this->u['H1'], ComplaintLevel::VeryConfidential);
    expect(ComplaintAccessLog::query()->where('action', 'level_raised')->sole()->meta['as'])->toBe('handler');

    cmxActingAs($this->u['DEP']);
    $rows = collect($this->getJson('/api/v1/complaint-access-logs?per_page=100&complaint_ref='.app(ComplaintReference::class)->of($complaint->id))->assertOk()->json('data'));
    expect($rows->pluck('user_id')->filter()->intersect([$this->u['H1']->id])->all())->toBe([])
        ->and($rows->where('actor', 'assigned_handler')->count())->toBeGreaterThanOrEqual(2); // the view + the raise
});

it('has no per-user filter in the oversight any more', function () {
    cmxScenario($this->org, 'C', 'open');
    cmxScenario($this->org, 'N', 'open');
    cmxActingAs($this->u['DEP']);

    $this->getJson("/api/v1/complaint-access-logs?user_id={$this->u['P']->id}")->assertOk()
        ->assertJsonPath('meta.total', ComplaintAccessLog::query()->count());
});
