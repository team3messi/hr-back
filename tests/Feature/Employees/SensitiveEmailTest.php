<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Actions\UpdateEmployee;
use Modules\Identity\Models\User;

/*
| V21: the login e-mail of a sensitive account (ceo, deputy_ceo, hr, system_admin) follows V7. HR can't redirect the
| CEO's e-mail and take the account over through a reset link; every such change notifies the CEO and the Deputy.
*/

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->hr = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']);
    $this->ceo = tap(User::factory()->forEmployee()->create(['email' => 'ceo@x.test']))->assignRole(['employee', 'ceo']);
    $this->deputy = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'deputy_ceo']);
    $this->ceo->employee?->update(['email' => 'ceo@x.test']);
});

it('refuses HR an e-mail change on a sensitive account (403 before validation); other fields stay editable', function (string $who) {
    $target = match ($who) {
        'ceo' => $this->ceo,
        'deputy' => $this->deputy,
        default => tap(User::factory()->forEmployee()->create())->assignRole(['employee', $who]),
    };
    $before = $target->fresh()->email;
    Sanctum::actingAs($this->hr);

    $this->patchJson("/api/v1/employees/{$target->employee_id}", ['email' => 'hr.private@x.test'])->assertForbidden();
    $this->patchJson("/api/v1/employees/{$target->employee_id}", ['email' => 'not-an-email'])->assertForbidden(); // no validation leak
    expect($target->fresh()->email)->toBe($before);

    $this->patchJson("/api/v1/employees/{$target->employee_id}", ['phone' => '07700000000'])->assertOk();
})->with(['ceo', 'deputy', 'hr', 'system_admin']);

it('lets HR change an ordinary employee\'s e-mail (the login follows, no notice)', function () {
    $staff = tap(User::factory()->forEmployee()->create())->assignRole('employee');
    Sanctum::actingAs($this->hr);

    $this->patchJson("/api/v1/employees/{$staff->employee_id}", ['email' => 'new.staff@x.test'])->assertOk();

    expect($staff->fresh()->email)->toBe('new.staff@x.test')
        ->and($this->ceo->notifications()->count())->toBe(0);
});

it('lets V7\'s actor change it in the action (the Deputy for the CEO) and notifies the CEO and the Deputy; nobody else', function () {
    $employee = $this->ceo->employee()->firstOrFail();

    expect(fn () => app(UpdateEmployee::class)->handle($employee, ['email' => 'x1@x.test'], null, $this->hr))->toThrow(AuthorizationException::class)
        ->and(fn () => app(UpdateEmployee::class)->handle($employee->fresh(), ['email' => 'x2@x.test'], null, null))->toThrow(AuthorizationException::class)
        ->and(fn () => app(UpdateEmployee::class)->handle($employee->fresh(), ['email' => 'x3@x.test'], null, $this->ceo))->toThrow(AuthorizationException::class); // never self
    expect($this->ceo->fresh()->email)->toBe('ceo@x.test');

    app(UpdateEmployee::class)->handle($employee->fresh(), ['email' => 'ceo.new@x.test'], null, $this->deputy);

    expect($this->ceo->fresh()->email)->toBe('ceo.new@x.test')
        ->and($this->ceo->notifications()->where('type', 'identity.sensitive_email_changed')->count())->toBe(1)
        ->and($this->deputy->notifications()->where('type', 'identity.sensitive_email_changed')->count())->toBe(1);
});
