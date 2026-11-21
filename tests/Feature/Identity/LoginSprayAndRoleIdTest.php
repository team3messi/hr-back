<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Actions\Login;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->travelTo('2026-11-22 10:00:00');
});

describe('G-14: login throttling per IP across accounts', function () {
    it('answers 429 once one IP has failed 30 times on different logins, audits that window once, then recovers', function () {
        User::factory()->create(['email' => 'ali@company.test']);

        for ($i = 0; $i < Login::MAX_FAILED_ATTEMPTS_PER_IP; $i++) {
            $this->postJson('/api/v1/auth/login', ['login' => "user{$i}@spray.test", 'password' => 'Winter2026!'])->assertUnprocessable();
        }

        // Even a right password from that IP is refused while it is throttled; only the first refusal is audited.
        $this->postJson('/api/v1/auth/login', ['login' => 'ali@company.test', 'password' => 'password1'])->assertTooManyRequests();
        $this->postJson('/api/v1/auth/login', ['login' => 'other@spray.test', 'password' => 'x'])->assertTooManyRequests()->assertJsonValidationErrors('login');

        expect(AuditLog::query()->where('action', AuditAction::LoginThrottled)->count())->toBe(1);

        $this->travel(61)->seconds();
        $this->postJson('/api/v1/auth/login', ['login' => 'ali@company.test', 'password' => 'password1'])->assertOk();
    });

    it('does not throttle another IP, and successful logins do not count', function () {
        User::factory()->create(['email' => 'ali@company.test']);

        for ($i = 0; $i < Login::MAX_FAILED_ATTEMPTS_PER_IP; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
                ->postJson('/api/v1/auth/login', ['login' => "user{$i}@spray.test", 'password' => 'Winter2026!']);
        }

        for ($i = 0; $i < Login::MAX_FAILED_ATTEMPTS_PER_IP + 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])
                ->postJson('/api/v1/auth/login', ['login' => 'ali@company.test', 'password' => 'password1'])->assertOk();
        }
    });
});

describe('G-25: role ids on PUT roles/{role}/permissions', function () {
    it('answers 403 to a caller without roles.manage, whatever the id', function (string $id) {
        Sanctum::actingAs(tap(User::factory()->create())->assignRole('employee'));

        $this->putJson("/api/v1/roles/{$id}/permissions", ['permissions' => []])->assertForbidden();
    })->with(['abc', '1', '99999999999999999999']);

    it('answers 404 (never 500) to the system admin for a non-numeric, oversized or unknown id', function (string $id) {
        Sanctum::actingAs(tap(User::factory()->create())->assignRole('system_admin'));

        $this->putJson("/api/v1/roles/{$id}/permissions", ['permissions' => []])->assertNotFound();
    })->with(['abc', '1e3', '-1', '99999999999999999999', '999999']);

    it('still updates a real role by its numeric id', function () {
        $role = Role::findByName('storekeeper');
        Sanctum::actingAs(tap(User::factory()->create())->assignRole('system_admin'));

        expect($this->putJson("/api/v1/roles/{$role->id}/permissions", ['permissions' => []])->status())->not->toBe(500)->not->toBe(404);
    });
});

describe('G-14 re-verification', function () {
    it('keys IPv4 by address and IPv6 by its /64 (IPv4-mapped IPv6 as IPv4)', function () {
        expect(Login::clientKey('10.0.0.1'))->toBe('10.0.0.1')
            ->and(Login::clientKey('2001:db8:1:2::1'))->toBe(Login::clientKey('2001:db8:1:2:ffff:ffff:ffff:ffff'))
            ->and(Login::clientKey('2001:db8:1:2::1'))->not->toBe(Login::clientKey('2001:db8:1:3::1'))
            ->and(Login::clientKey('::ffff:10.0.0.1'))->toBe('10.0.0.1');
    });

    it('locks change-password for a minute after 5 wrong current passwords, even for the right one, then allows it', function () {
        $user = tap(User::factory()->create())->assignRole('employee');
        Sanctum::actingAs($user);
        $body = fn (string $current): array => ['current_password' => $current, 'password' => 'N3w-Secret-Pass!2026', 'password_confirmation' => 'N3w-Secret-Pass!2026'];

        for ($i = 0; $i < Login::MAX_FAILED_ATTEMPTS; $i++) {
            $this->postJson('/api/v1/auth/change-password', $body("guess-{$i}"))->assertUnprocessable();
        }

        $this->postJson('/api/v1/auth/change-password', $body('password1'))->assertTooManyRequests()->assertJsonValidationErrors('current_password');

        $this->travel(61)->seconds();
        $this->postJson('/api/v1/auth/change-password', $body('password1'))->assertOk();
    });

    it('does not count a new-password mistake as a guess', function () {
        $user = tap(User::factory()->create())->assignRole('employee');
        Sanctum::actingAs($user);

        for ($i = 0; $i < Login::MAX_FAILED_ATTEMPTS + 2; $i++) {
            $this->postJson('/api/v1/auth/change-password', ['current_password' => 'password1', 'password' => 'short', 'password_confirmation' => 'short'])
                ->assertUnprocessable()->assertJsonValidationErrors('password');
        }
    });
});
