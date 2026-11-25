<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (decision A3). GET handovers/{id}/print-link → {url, expires_at}: a 5-minute signed link bound to
 * the requester (`by`), like the other file links. The signed print route re-checks at open: the requester is active
 * and may still view the handover. Another user (a URL re-signed or edited for someone else) → 403; expired → 403;
 * requester deactivated or no longer allowed → 403. The response carries `Cache-Control: no-store` and
 * `X-Content-Type-Options: nosniff`. The Bearer route keeps its policy.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Modules\Store\Enums\RecipientType;
use Modules\Store\Models\StoreItem;
use Modules\Store\Services\HandoverService;

require_once dirname(__DIR__, 2).'/Feature/Store/StoreHelpers.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    Storage::fake('local');
    $this->travelTo('2026-11-20 10:00:00');
    $this->s = stSetup();
    $paper = StoreItem::factory()->create(['name_ar' => 'ورق']);
    stStock($paper, '10');
    $this->handover = app(HandoverService::class)->direct(RecipientType::Employee, $this->s['employee']->id, null, [['item_id' => $paper->id, 'quantity' => '2', 'unit_ids' => []]], $this->s['keeper'], 'Kit', null);
});

/** The recipient asks for a print link; returns the signed URL. */
function a3Link($test, $user): string
{
    Sanctum::actingAs($user);
    $r = $test->getJson("/api/v1/handovers/{$test->handover->id}/print-link");
    expect($r->status())->toBe(200, 'A3: print-link answered '.$r->status())
        ->and($r->json('data.expires_at') ?? $r->json('expires_at'))->not->toBeNull();
    app('auth')->forgetGuards();

    return (string) ($r->json('data.url') ?? $r->json('url'));
}

it('A3: the signed print link opens without a token for 5 minutes, with no-store and nosniff', function () {
    $url = a3Link($this, $this->s['user']);

    $page = $this->get($url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    expect((string) $page->headers->get('Cache-Control'))->toContain('no-store')
        ->and($page->getContent())->toContain($this->handover->number);

    $this->travel(6)->minutes();
    $this->get($url)->assertForbidden();
});

it('A3: a link edited for another user, or a tampered signature, is refused (403)', function () {
    $url = a3Link($this, $this->s['user']);
    $other = userWithRoles();

    $this->get(preg_replace('/([?&]by=)[^&]+/', '${1}'.$other->id, $url))->assertForbidden();
    $this->get(preg_replace('/signature=[^&]+/', 'signature='.str_repeat('0', 64), $url))->assertForbidden();
});

it('A3: the link stops working when the requester is deactivated or may no longer view the handover', function () {
    $url = a3Link($this, $this->s['keeper']);
    $this->s['keeper']->update(['is_active' => false]);
    $this->get($url)->assertForbidden();

    $hrUrl = a3Link($this, $this->s['hr']);
    $this->s['hr']->syncRoles(['employee']); // loses store.view_all
    $this->get($hrUrl)->assertForbidden();
});

it('A3: someone who can\'t view the handover gets no print link', function () {
    Sanctum::actingAs(userWithRoles());
    expect($this->getJson("/api/v1/handovers/{$this->handover->id}/print-link")->status())->toBeIn([403, 404]);
});

it('A3 guard: the Bearer print route keeps its policy', function () {
    Sanctum::actingAs($this->s['user']);
    $this->get("/api/v1/handovers/{$this->handover->id}/print")->assertOk();
    Sanctum::actingAs(userWithRoles());
    // RA-1 / A.18 (2026-11-25): a user who may not see the handover gets 404, like an unknown id.
    $this->get("/api/v1/handovers/{$this->handover->id}/print")->assertNotFound();
});
