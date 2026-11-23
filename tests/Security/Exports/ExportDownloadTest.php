<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (the decisions item 2 + item 5 bullet 5, the API contract (docs/DECISIONS.md), owner decision Q5(a) 24 h lifetime).
 * Scenario: an export link is leaked or forwarded, used after the file expired, used after the requester lost the list
 * permission or was deactivated, or its signature is edited.
 * SAFE: GET exports/{id}, download-link: requester only (404 for others); the signed file: another user → 403, expired
 * → 410, requester lost the permission or deactivated → 403, bad signature → 403; download-link while not done → 409.
 * Q5(a): the file lives 24 h: expires_at = finished/created + 24 h; after it the row is kept with status `expired`
 * and the file answers 410.
 * Contract note: (a) [superseded by the project security review: "another user" = the link re-pointed to another user's `by`] the file route
 * must compare the caller with the requester when a caller is authenticated. (b) No cleanup command name is defined, so
 * the expiry is asserted through GET exports/{id} (`expired`) and the file response (410), not by running the scheduler.
 * (c) The 409 case uses Queue::fake so the export stays `queued` (no exports model needed).
 * FAILS today: the exports routes do not exist (404).
 */

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;

require_once __DIR__.'/ExportsSupport.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->x = expWorld();
    $this->hr = expViewer($this->x, 'hr');
});

it('EXP: (5) only the requester sees the export and gets a link', function () {
    $id = expRun($this->hr, 'employees', []);
    foreach ([$this->x->w->admin, $this->x->w->employee, $this->x->w->sysadmin] as $other) {
        Sanctum::actingAs($other->fresh());
        $this->getJson("/api/v1/exports/{$id}")->assertNotFound();
        $this->getJson("/api/v1/exports/{$id}/download-link")->assertNotFound();
        expect(collect($this->getJson('/api/v1/exports')->assertOk()->json('data'))->pluck('id')->all())->not->toContain($id);
    }
    Sanctum::actingAs($this->hr);
    expect(collect($this->getJson('/api/v1/exports')->assertOk()->json('data'))->pluck('id')->all())->toContain($id);
});

it('EXP: (5) the download link has the contract shape and expires in 5 minutes', function () {
    $id = expRun($this->hr, 'employees', []);
    $link = expLink($this->hr, $id)->assertOk();
    $expires = $link->json('data.expires_at') ?? $link->json('expires_at');
    expect(expLinkUrl($link))->toContain("exports/{$id}/file")->toContain('signature=')
        ->and(abs(now()->addMinutes(5)->diffInSeconds(CarbonImmutable::parse((string) $expires))))->toBeLessThan(5.0);
    $this->get(expLinkUrl($link))->assertOk();
});

it('EXP: (5) the link re-pointed to another user → 403', function () {
    // The security review's decision (consistent with A3 and every other signed file route): the link is opened without a token,
    // so "another user" means a link whose `by` names someone else (or was made for them): never the requester's file.
    $id = expRun($this->hr, 'employees', []);
    $url = expLinkUrl(expLink($this->hr, $id)->assertOk());
    foreach ([$this->x->w->admin, $this->x->w->employee] as $other) {
        $forged = (string) preg_replace('/([?&]by=)[^&]+/', '${1}'.$other->id, $url);
        expect($this->get($forged)->status())->toBe(403, 'EXP: a link re-pointed to another user opens the export');
    }
});

it('EXP: (5) a tampered signature → 403', function () {
    $id = expRun($this->hr, 'employees', []);
    $url = expLinkUrl(expLink($this->hr, $id)->assertOk());
    $tampered = preg_replace_callback('/signature=([0-9a-f])/', fn ($m) => 'signature='.($m[1] === 'a' ? 'b' : 'a'), $url);
    expect($tampered)->not->toBe($url);
    expect($this->get((string) $tampered)->status())->toBe(403);
    expect($this->get(str_replace('signature=', 'x=', $url))->status())->toBe(403);
});

it('EXP: (5) the requester lost the list permission → 403 at download', function () {
    $id = expRun($this->hr, 'employees', []);
    $url = expLinkUrl(expLink($this->hr, $id)->assertOk());
    $this->hr->removeRole('hr');
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    // The HR user is also the HRD manager: drop that too so the employees list is really closed to them.
    $this->x->w->hrd->update(['manager_employee_id' => null]);
    Sanctum::actingAs($this->hr->fresh());
    expect($this->getJson('/api/v1/employees')->status())->toBe(403, 'setup: the employees list is still open');
    expect($this->get($url)->status())->toBe(403, 'EXP: download after losing the list permission');
});

it('EXP: (5) the requester was deactivated → 403 at download', function () {
    $id = expRun($this->hr, 'employees', []);
    $url = expLinkUrl(expLink($this->hr, $id)->assertOk());
    $this->hr->forceFill(['is_active' => false])->save();
    app('auth')->forgetGuards();
    expect($this->get($url)->status())->toBe(403);
});

it('EXP: (5)(Q5a) after 24 h the export is expired: status `expired`, the file → 410, a new link → 409', function () {
    $id = expRun($this->hr, 'employees', []);
    Sanctum::actingAs($this->hr);
    $show = $this->getJson("/api/v1/exports/{$id}")->assertOk();
    $expiresAt = CarbonImmutable::parse((string) $show->json('data.expires_at'));
    expect(abs(now()->addHours(24)->diffInSeconds($expiresAt)))->toBeLessThan(120.0, 'EXP: file lifetime is not 24 h');

    $this->travelTo($expiresAt->subMinutes(2));
    $url = expLinkUrl(expLink($this->hr, $id)->assertOk());
    $this->travelTo($expiresAt->addMinute());
    app('auth')->forgetGuards();
    expect($this->get($url)->status())->toBe(410, 'EXP: an expired export file must answer 410');

    Sanctum::actingAs($this->hr->fresh());
    $this->getJson("/api/v1/exports/{$id}")->assertOk()->assertJsonPath('data.status', 'expired');
    expLink($this->hr->fresh(), $id)->assertStatus(409);
});

it('EXP: (5) download-link while the export is not done → 409', function () {
    Queue::fake();
    $r = expPost($this->hr, 'employees', []);
    expect($r->status())->toBe(202);
    $id = (string) $r->json('data.id');
    Sanctum::actingAs($this->hr);
    $this->getJson("/api/v1/exports/{$id}")->assertOk()->assertJsonPath('data.status', 'queued');
    expLink($this->hr, $id)->assertStatus(409);
});

it('EXP: (5) GET exports/{id} has the contract fields', function () {
    $id = expRun($this->hr, 'employees', []);
    Sanctum::actingAs($this->hr);
    $this->getJson("/api/v1/exports/{$id}")->assertOk()->assertJsonStructure(['data' => [
        'id', 'list', 'format', 'status', 'row_count', 'created_at', 'finished_at', 'expires_at',
    ]])->assertJsonPath('data.list', 'employees')->assertJsonPath('data.format', 'xlsx');
});
