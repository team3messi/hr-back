<?php

declare(strict_types=1);

/*
 * BYPASS PROBE (re-verification of A3). Target: tests/Security/Store/.
 * Fix: Store/routes/requests.php:31 (signed route outside auth:sanctum), Store/Actions/RenderSignedHandoverPrint.php:22
 * (re-checks only `is_active` + Gate view for the `by` user).
 * Scenarios:
 * 1. The link is minted, then the account's password is reset (V36: no forced change afterwards): print-file must
 *    refuse the link minted with the old password.
 * SAFE: 403 (the account is not usable). Hardening / parity with account.usable; other file routes may share this.
 * 2. A Bearer token alone (no signature) on print-file → 403 (the signature is the only key).
 * 3. A valid signature for handover A replayed on handover B's path → 403 (the signature covers the path).
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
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
    $this->other = app(HandoverService::class)->direct(RecipientType::Employee, $this->s['manager']->id, null, [['item_id' => $paper->id, 'quantity' => '1', 'unit_ids' => []]], $this->s['keeper'], 'Kit', null);
});

function a3bLink($test, $user, string $handoverId): string
{
    Sanctum::actingAs($user);
    $url = (string) $test->getJson("/api/v1/handovers/{$handoverId}/print-link")->assertOk()->json('data.url');
    app('auth')->forgetGuards();

    return $url;
}

it('A3 bypass: a link minted before a password reset stops working', function () {
    $url = a3bLink($this, $this->s['keeper'], $this->handover->id);
    // V36 (client decision): a reset no longer forces a change at first sign-in, so the reset is the password write
    // itself (the link's password stamp no longer matches); before V36 this set must_change_password.
    $this->s['keeper']->forceFill(['password' => Hash::make('Reset-'.bin2hex(random_bytes(6)))])->save();

    $this->get($url)->assertForbidden();
});

it('A3 bypass: print-file with a Bearer token but no signature is refused', function () {
    Sanctum::actingAs($this->s['keeper']);
    $this->get("/api/v1/handovers/{$this->handover->id}/print-file?by={$this->s['keeper']->id}")->assertForbidden();
});

it('A3 bypass: a signature for one handover does not open another', function () {
    $url = a3bLink($this, $this->s['keeper'], $this->handover->id);

    $this->get(str_replace($this->handover->id, $this->other->id, $url))->assertForbidden();
});
