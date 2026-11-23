<?php

declare(strict_types=1);

/*
 * BYPASS PROBES (security review, re-verification of the developer round-2 fixes). Target: tests/Security/Identity/.
 * G-24: Rules/EmailNotTaken + trim/lower mutators + unique lower(email). Bypass attempts: surrounding whitespace and
 * upper case on PATCH /employees (the G-41 pending path) and on POST /employees against a SOFT-DELETED employee's
 * email: SAFE = 422 on `email`, never 500, never a second login.
 * L-A3 half 2: User saving hook stamps password_changed_at; EnsureSignedRequesterUsable refuses links issued before it.
 * Bypass attempt: the public forgot-password → reset-password flow (not change-password). SAFE = the old link 403,
 * and a link minted after the reset still opens (no over-refusal).
 */

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Organization\Models\JobTitle;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

require_once __DIR__.'/../Exports/ExportsSupport.php';

/** Public forgot → reset for $user; returns the reset-password status. */
function s4rResetViaLink($test, User $user, string $password): int
{
    Notification::fake();
    app('auth')->forgetGuards();
    $test->postJson('/api/v1/auth/forgot-password', ['email' => $user->email]);
    $token = null;
    foreach (Notification::sent($user, ResetPassword::class) as $n) {
        $token = $n->token;
    }
    expect($token)->toBeString('setup: no reset link was sent');

    return $test->postJson('/api/v1/auth/reset-password', [
        'token' => $token, 'email' => $user->email, 'password' => $password, 'password_confirmation' => $password,
    ])->status();
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
});

it('BYPASS L-A3: a link minted before a forgot/reset-password reset is refused; a link minted after it opens', function () {
    $x = expWorld();
    $hr = expViewer($x, 'hr');
    $id = expRun($hr, 'employees', []);
    $old = expLinkUrl(expLink($hr, $id)->assertOk());

    $this->travel(5)->seconds();
    expect(s4rResetViaLink($this, $hr->fresh(), 'Reset-Via-Link-2026!'))->toBe(200);
    expect($hr->fresh()->password_changed_at)->not->toBeNull('L-A3: the reset did not stamp password_changed_at');

    $this->travel(5)->seconds();
    app('auth')->forgetGuards();
    expect($this->get($old)->status())->toBe(403, 'BYPASS L-A3: a link minted before the reset still opens the file');

    $fresh = expLinkUrl(expLink($hr->fresh(), $id)->assertOk());
    app('auth')->forgetGuards();
    $this->travel(5)->seconds();
    expect($this->get($fresh)->status())->toBe(200, 'L-A3 over-refusal: a link minted after the reset is refused');
});

it('BYPASS G-24: PATCH /employees with another login email in upper case and padded is refused (422 email)', function () {
    $w = CoreWorld::build();
    Sanctum::actingAs($w->hr);
    $r = $this->patchJson("/api/v1/employees/{$w->employee->employee->id}", ['email' => '  '.strtoupper((string) $w->ceo->email).'  ']);

    expect($r->status())->toBe(422, 'BYPASS G-24: '.$r->status())
        ->and(array_keys((array) $r->json('errors')))->toContain('email')
        ->and(User::query()->whereRaw('lower(email) = ?', [strtolower((string) $w->ceo->email)])->count())->toBe(1)
        ->and(User::query()->whereRaw('lower(pending_email) = ?', [strtolower((string) $w->ceo->email)])->count())->toBe(0);
});

it('BYPASS G-24: POST /employees reusing a SOFT-DELETED employee\'s email (other case, padded) is refused (422 email)', function () {
    $w = CoreWorld::build();
    $gone = Employee::factory()->inDepartment($w->ops)->create(['email' => 'gone.person@example.test']);
    $gone->delete();

    Sanctum::actingAs($w->hr);
    $r = $this->postJson('/api/v1/employees', [
        'employee_number' => 'E-S4R-DEL',
        'full_name_ar' => 'موظف',
        'department_id' => $w->ops->id,
        'job_title_id' => JobTitle::factory()->create()->id,
        'hire_date' => '2026-11-01',
        'employment_type' => 'permanent',
        'gender' => 'female',
        'email' => ' Gone.Person@EXAMPLE.test ',
    ]);

    expect($r->status())->toBe(422, 'BYPASS G-24: '.$r->status())
        ->and(array_keys((array) $r->json('errors')))->toContain('email');
});

it('G-24 guard: an email is stored trimmed and lower-cased, and forgot-password in another case reaches the account', function () {
    $w = CoreWorld::build();
    Sanctum::actingAs($w->hr);
    $r = $this->postJson('/api/v1/employees', [
        'employee_number' => 'E-S4R-NEW',
        'full_name_ar' => 'موظف',
        'department_id' => $w->ops->id,
        'job_title_id' => JobTitle::factory()->create()->id,
        'hire_date' => '2026-11-01',
        'employment_type' => 'permanent',
        'gender' => 'female',
        'email' => '  New.Hire@Example.TEST ',
    ]);
    expect($r->status())->toBeIn([200, 201]);
    expect(Employee::query()->where('employee_number', 'E-S4R-NEW')->value('email'))->toBe('new.hire@example.test');

    Notification::fake();
    app('auth')->forgetGuards();
    $this->postJson('/api/v1/auth/forgot-password', ['email' => strtoupper((string) $w->hr->email)]);
    Notification::assertSentTo($w->hr->fresh(), ResetPassword::class);
});
