<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (final security review, part C: secrets, dependencies, production readiness; 2026-11-25).
 * Target: tests/Security/Platform/. Specs first; fixed and untagged 2026-11-25.
 *
 * RC-01 (Low) `hr:production-check` does not check the refresh-token cookie or the frontend origin:
 *   (a) HR_REFRESH_COOKIE_SECURE=false in production sends the 90-day refresh token over plain HTTP; the check passes.
 *   (b) CORS / FRONTEND_URL left at an http:// origin (the default is http://localhost:5173) in production: the check
 *       passes, CORS trusts a plain-http origin with credentials, and reset / confirm-email links point there.
 *   SAFE: the check fails, naming HR_REFRESH_COOKIE_SECURE / CORS_ALLOWED_ORIGINS (FRONTEND_URL).
 * RC-02 (Low) Sensitive file responses without `Cache-Control: no-store`: request attachments (including restricted
 *   medical ones) and the authenticated handover print page answer `no-cache, private`, so the browser may keep the
 *   file on disk (shared office PCs). Complaints, letters, exports, CVs, certificates already send no-store.
 *   SAFE: `no-store` on every file / printable response.
 * RC-03 (Low) Pages served as text/html from the API origin (handover print) carry no Content-Security-Policy. The
 *   values are escaped today; but any future escaping slip on the API origin can POST /api/v1/auth/refresh (same
 *   origin, the SameSite=Strict cookie is sent) and mint an access token. SAFE: a CSP such as
 *   `default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'` on every HTML response.
 * RC-04 (Low) JSON API responses carry no baseline security headers (`X-Content-Type-Options: nosniff`); the
 *   reference nginx block in docs/DEPLOYMENT.md adds only HSTS. SAFE: nosniff on every /api answer (middleware or
 *   nginx `add_header ... always`; this spec pins the app-level form).
 * RC-05 (Low) The password rules (P8: 8+, a letter and a number) accept the very passwords that
 *   `hr:production-check` refuses (KNOWN_DEFAULT_PASSWORDS, e.g. password1): a user can choose one, and the next
 *   production check then fails. SAFE: change-password refuses every KNOWN_DEFAULT_PASSWORDS entry (422).
 */

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Requests\Models\FaultReport;
use Modules\Requests\Services\AttachmentStore;
use Modules\Shared\Console\ProductionCheckCommand;
use Modules\Store\Enums\RecipientType;
use Modules\Store\Models\StoreItem;
use Modules\Store\Services\HandoverService;

require_once dirname(__DIR__, 2).'/Feature/Store/StoreHelpers.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
});

/** A production-like configuration that passes hr:production-check today, with $overrides on top. */
function rcProduction(array $overrides = []): void
{
    config([
        'app.debug' => false,
        'app.env' => 'production',
        'mail.default' => 'smtp',
        'hr.complaints.key' => 'base64:'.base64_encode(random_bytes(32)),
        'filesystems.disks.local.serve' => false,
        'hr.auth.refresh_cookie.secure' => true,
        'cors.allowed_origins' => ['https://hr.example.com'],
        'hr.frontend_url' => 'https://hr.example.com',
        ...$overrides,
    ]);
    app()['env'] = 'production';
    DB::table('users')->update(['password' => Hash::make('Str0ng-'.bin2hex(random_bytes(8)))]);
}

it('RC-01 baseline: the production-like configuration passes the check (guard)', function () {
    rcProduction();

    $this->artisan('hr:production-check')->assertSuccessful();
});

it('RC-01a: the check fails when the refresh cookie is not Secure', function () {
    rcProduction(['hr.auth.refresh_cookie.secure' => false]);

    $this->artisan('hr:production-check')
        ->expectsOutputToContain('HR_REFRESH_COOKIE_SECURE')
        ->assertFailed();
});

it('RC-01b: the check fails when CORS trusts a plain-http origin (the localhost default)', function () {
    rcProduction(['cors.allowed_origins' => ['http://localhost:5173']]);

    $this->artisan('hr:production-check')
        ->expectsOutputToContain('CORS_ALLOWED_ORIGINS')
        ->assertFailed();
});

it('RC-02: a restricted request attachment is served with Cache-Control no-store', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $reporter = User::factory()->forEmployee(Employee::factory()->create())->create();
    $reporter->assignRole(Role::Employee->value);
    $report = FaultReport::factory()->forReporter($reporter->employee()->firstOrFail())->create();
    $attachment = app(AttachmentStore::class)->store($report, UploadedFile::fake()->create('medical.pdf', 20, 'application/pdf'), null, true);

    Sanctum::actingAs($reporter);
    $url = (string) $this->getJson("/api/v1/attachments/{$attachment->id}/download")->assertOk()->json('data.url');
    app('auth')->forgetGuards();

    $cache = (string) $this->get($url)->assertOk()->headers->get('Cache-Control');
    expect($cache)->toContain('no-store');
});

/** A handover the keeper may print (the A3 probe's setup). */
function rcHandover(): array
{
    Storage::fake('local');
    $s = stSetup();
    $paper = StoreItem::factory()->create(['name_ar' => 'ورق']);
    stStock($paper, '10');
    $handover = app(HandoverService::class)->direct(RecipientType::Employee, $s['employee']->id, null, [['item_id' => $paper->id, 'quantity' => '2', 'unit_ids' => []]], $s['keeper'], 'Kit', null);

    return [$s['keeper'], $handover];
}

it('RC-02: the authenticated handover print page is served with Cache-Control no-store', function () {
    [$keeper, $handover] = rcHandover();
    Sanctum::actingAs($keeper);

    $cache = (string) $this->get("/api/v1/handovers/{$handover->id}/print")->assertOk()->headers->get('Cache-Control');
    expect($cache)->toContain('no-store');
});

it('RC-03: HTML pages served from the API origin carry a restrictive Content-Security-Policy', function () {
    [$keeper, $handover] = rcHandover();

    Sanctum::actingAs($keeper);
    $direct = $this->get("/api/v1/handovers/{$handover->id}/print")->assertOk();
    $url = (string) $this->getJson("/api/v1/handovers/{$handover->id}/print-link")->assertOk()->json('data.url');
    app('auth')->forgetGuards();
    $signed = $this->get($url)->assertOk();

    foreach (['print' => $direct, 'print-file' => $signed] as $where => $response) {
        $csp = (string) $response->headers->get('Content-Security-Policy');
        // toContain() is variadic (every argument is a needle), so the location goes into the message instead.
        expect(str_contains($csp, "default-src 'none'"))->toBeTrue("RC-03 ({$where}): no default-src 'none' in: {$csp}")
            ->and(str_contains($csp, "frame-ancestors 'none'"))->toBeTrue("RC-03 ({$where}): no frame-ancestors 'none' in: {$csp}")
            ->and(str_contains($csp, 'script-src'))->toBeFalse("RC-03 ({$where}): the policy allows scripts: {$csp}");
    }
});

it('RC-04: JSON API answers carry X-Content-Type-Options: nosniff', function () {
    $this->getJson('/api/v1/auth/me')->assertUnauthorized()->assertHeader('X-Content-Type-Options', 'nosniff');
    $this->postJson('/api/v1/auth/login', ['login' => 'nobody@x.test', 'password' => 'wrong-pass1'])
        ->assertUnprocessable()->assertHeader('X-Content-Type-Options', 'nosniff');
});

it('RC-05: change-password refuses every password the production check calls a known default', function (string $known) {
    $user = User::factory()->create(['password' => 'Curr3nt-Pass']);
    Sanctum::actingAs($user);

    $this->postJson('/api/v1/auth/change-password', [
        'current_password' => 'Curr3nt-Pass',
        'password' => $known,
        'password_confirmation' => $known,
    ])->assertUnprocessable()->assertJsonValidationErrors('password');
})->with(fn () => array_values(array_filter(
    ProductionCheckCommand::KNOWN_DEFAULT_PASSWORDS,
    // Only the entries P8 accepts today (8+, a letter and a number); the others are refused already.
    fn (string $p): bool => mb_strlen($p) >= 8 && preg_match('/\pL/u', $p) === 1 && preg_match('/\d/', $p) === 1,
)));
