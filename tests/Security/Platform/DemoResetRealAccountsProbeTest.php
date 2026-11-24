<?php

declare(strict_types=1);

/*
 * SECURITY PROBE (hr:demo-reset, light review, security review, 2026-11-24). Target: tests/Security/Platform/.
 * The command refuses when any ACTIVE account outside @demo.test exists (real data), except the HR_ADMIN_EMAIL initial
 * admin. L-DEMO2: an active account WITHOUT an email (sign-in by employee number) is real data too, and must count.
 * (The test database is refused anyway, later; the probe tells the refusals apart by their message.)
 * L-DEMO2 fixed and accepted 2026-11-24 (security review): untagged.
 */

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Models\User;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    config(['hr.complaints.key' => 'base64:'.base64_encode(random_bytes(32)), 'hr.initial_admin.email' => 'admin@company.example']);
    app()['env'] = 'local';
});

afterEach(fn () => app()['env'] = 'testing');

function demoResetOutput(): array
{
    $code = Artisan::call('hr:demo-reset', ['--force' => true]);

    return [$code, Artisan::output()];
}

it('L-DEMO2: an active account without an email counts as real data', function () {
    User::factory()->create(['email' => null, 'is_active' => true]);
    [$code, $out] = demoResetOutput();
    expect($code)->not->toBe(0)
        ->and(str_contains($out, 'outside @demo.test'))->toBeTrue("L-DEMO2: an email-less active account is not treated as real data:\n{$out}");
});

it('guard: an active real email account is refused as real data; the initial admin alone and disabled accounts are not', function () {
    $real = User::factory()->create(['email' => 'someone@company.example', 'is_active' => true]);
    [$code, $out] = demoResetOutput();
    expect($code)->not->toBe(0)->and(str_contains($out, 'someone@company.example'))->toBeTrue($out);

    $real->forceFill(['is_active' => false])->save();
    User::factory()->create(['email' => 'ADMIN@company.example', 'is_active' => true]);
    User::factory()->create(['email' => 'hr@DEMO.test', 'is_active' => true]);
    [, $out] = demoResetOutput();
    expect(str_contains($out, 'outside @demo.test'))->toBeFalse("the initial admin / demo / disabled accounts count as real:\n{$out}")
        ->and(str_contains($out, 'test database'))->toBeTrue("setup: the test-database refusal did not follow:\n{$out}");
});
