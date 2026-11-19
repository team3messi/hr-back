<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;
use Modules\Shared\Services\AuditLogger;

beforeEach(fn () => $this->seed(RolesAndPermissionsSeeder::class));

it('lists entries newest first with the actor name', function (string $role) {
    $this->travelTo('2026-11-01 10:00:00');
    $viewer = tap(User::factory()->create(['name' => 'Viewer']))->assignRole($role);
    Sanctum::actingAs($viewer);

    app(AuditLogger::class)->record(AuditAction::Logout, $viewer, meta: ['all_devices' => false]);
    $this->travelTo('2026-11-02 10:00:00');
    app(AuditLogger::class)->record(AuditAction::PasswordChanged, $viewer);

    $this->getJson('/api/v1/audit-logs?action=logout')->assertJsonCount(1, 'data');

    $response = $this->getJson('/api/v1/audit-logs')->assertOk()->assertJsonPath('meta.per_page', 15);

    $first = $response->json('data.0');
    expect($first['action'])->toBe('password_changed')
        ->and($first['actor'])->toBe(['id' => $viewer->id, 'name' => 'Viewer'])
        ->and($first['subject_id'])->toBe($viewer->id)
        ->and($first['subject_type'])->toBe(User::class);
})->with(['system_admin', 'administration']);

it('filters by actor, action, subject and date range', function () {
    $viewer = tap(User::factory()->create())->assignRole('system_admin');
    $other = User::factory()->create();
    $employee = Employee::factory()->create(); // logs "created" entries without an actor

    $this->travelTo('2026-11-10 12:00:00');
    $mine = app(AuditLogger::class)->record(AuditAction::Logout, $viewer, actorUserId: $viewer->id);
    $this->travelTo('2026-11-12 12:00:00');
    $theirs = app(AuditLogger::class)->record(AuditAction::Logout, $other, actorUserId: $other->id);

    Sanctum::actingAs($viewer);
    $ids = fn (string $query) => $this->getJson('/api/v1/audit-logs?'.$query)->assertOk()->json('data.*.id');

    expect($ids("actor_user_id={$viewer->id}"))->toBe([$mine->id])
        ->and($ids('action=logout'))->toBe([$theirs->id, $mine->id])
        ->and($ids('subject_type='.urlencode(Employee::class)."&subject_id={$employee->id}"))->toHaveCount(1)
        ->and($ids('action=logout&from=2026-11-11'))->toBe([$theirs->id])
        ->and($ids('action=logout&to=2026-11-10'))->toBe([$mine->id])
        ->and($ids('action=logout&from=2026-11-10&to=2026-11-12'))->toBe([$theirs->id, $mine->id]);
});

it('returns a null actor for anonymous entries', function () {
    Sanctum::actingAs(tap(User::factory()->create())->assignRole('system_admin'));
    AuditLog::query()->create(['occurred_at' => now(), 'action' => AuditAction::LoginFailed, 'meta' => ['login' => 'x']]);

    $this->getJson('/api/v1/audit-logs?action=login_failed')->assertOk()->assertJsonPath('data.0.actor', null);
});

it('validates the filters', function () {
    Sanctum::actingAs(tap(User::factory()->create())->assignRole('system_admin'));

    $this->getJson('/api/v1/audit-logs?actor_user_id=1&action=fly&subject_id=x&from=2026-13-01&per_page=0')
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['actor_user_id', 'action', 'subject_id', 'from', 'per_page']);

    $this->getJson('/api/v1/audit-logs?from=2026-11-10&to=2026-11-09')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('to');
});

it('is forbidden for other roles', function (string $role) {
    Sanctum::actingAs(tap(User::factory()->create())->assignRole($role));

    $this->getJson('/api/v1/audit-logs')->assertForbidden();
})->with(['employee', 'hr', 'ceo', 'auditor', 'owner']);

it('requires authentication', function () {
    $this->getJson('/api/v1/audit-logs')->assertUnauthorized();
});
