<?php

declare(strict_types=1);

/*
 * BYPASS PROBE (re-verification of G-35). Target: tests/Security/Identity/.
 * Fix under review: AuthTokens.php:29-41 (new family → family_started_at = now; rotation passes the start on),
 * RefreshSession.php:91-100, RefreshToken::familyStart() (RefreshToken.php:47-50: family_started_at ?? created_at),
 * migration 2026_11_22_140000 (backfill = MIN(created_at) of the family's SURVIVING rows).
 * Paths that issue refresh tokens: Login.php:78 and ChangePassword.php:32 (both new families, both need the password),
 * RefreshSession (rotation). Reset / temporary password / approval / SensitiveGrant only revoke (no issue), so no other
 * path can start a fresh 90 days without the password.
 * Probes: (1) a legacy row with family_started_at NULL whose own created_at is > 90 days old is refused (fallback);
 * (2) the 90-day clock survives a child row created by rotation with NULL start (legacy child of a legacy family):
 * KNOWN residual: the fallback uses THIS row's created_at, so a legacy family with only recent surviving rows gets a
 * fresh window once (documented in the migration); this probe pins only (1) and a chain over the boundary.
 * SAFE behaviour: refresh answers 401 once the family's login is more than 90 days old.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Identity\Models\RefreshToken;
use Modules\Identity\Models\User;
use Modules\Identity\Services\AuthTokens;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->user = User::factory()->create(['email' => 'g35b@company.test']);
});

it('G-35 bypass: a legacy refresh row (family_started_at null, created 100 days ago, used yesterday) is refused', function () {
    $plain = Str::random(80);
    $row = RefreshToken::query()->create([
        'user_id' => $this->user->id, 'family_id' => (string) Str::uuid7(), 'token_hash' => AuthTokens::hash($plain),
        'family_started_at' => null, 'last_used_at' => now()->subDay(),
    ]);
    $row->forceFill(['created_at' => now()->subDays(100)])->saveQuietly();

    app('auth')->forgetGuards();
    $this->withoutToken()->withCredentials()->withUnencryptedCookie('hr_refresh_token', $plain)
        ->postJson('/api/v1/auth/refresh')->assertUnauthorized();
});

it('G-35 bypass: an explicit family start 91 days ago is refused even on a row created today', function () {
    $plain = Str::random(80);
    RefreshToken::query()->create([
        'user_id' => $this->user->id, 'family_id' => (string) Str::uuid7(), 'token_hash' => AuthTokens::hash($plain),
        'family_started_at' => now()->subDays(91), 'last_used_at' => now()->subHour(),
    ]);

    app('auth')->forgetGuards();
    $this->withoutToken()->withCredentials()->withUnencryptedCookie('hr_refresh_token', $plain)
        ->postJson('/api/v1/auth/refresh')->assertUnauthorized();
});
