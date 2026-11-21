<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Laravel\Sanctum\Sanctum;
use Modules\Documents\Models\DocumentType;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Leave\Models\LeaveType;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;
use Modules\Shared\Services\AuditLogger;

beforeEach(fn () => $this->seed(RolesAndPermissionsSeeder::class));

it('lists entries newest first with the actor name', function (string $role) {
    $this->travelTo('2026-11-01 10:00:00');
    $viewer = tap((in_array($role, ['ceo', 'deputy_ceo'], true) ? User::factory()->forEmployee() : User::factory())->create(['name' => 'Viewer']))->assignRole($role);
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
})->with(['system_admin', 'hr']);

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
    Sanctum::actingAs(tap((in_array($role, ['ceo', 'deputy_ceo'], true) ? User::factory()->forEmployee() : User::factory())->create())->assignRole($role));

    $this->getJson('/api/v1/audit-logs')->assertForbidden();
})->with(['employee', 'ceo', 'deputy_ceo', 'storekeeper']);

it('requires authentication', function () {
    $this->getJson('/api/v1/audit-logs')->assertUnauthorized();
});

it('shows private values (personal, free text, financial) only to HR; the system admin sees which fields changed (V11)', function () {
    $employee = Employee::factory()->create(['address' => 'Street 9, Baghdad', 'national_id_number' => '199912345678', 'phone' => '07701234567']);
    $employee->update(['address' => 'Street 10, Erbil', 'phone' => '07709999999']);

    $admin = tap(User::factory()->create())->assignRole('system_admin');
    $hr = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']);

    Sanctum::actingAs($admin);
    $entries = collect($this->getJson("/api/v1/audit-logs?subject_id={$employee->id}&per_page=100")->assertOk()->json('data'));
    $update = $entries->firstWhere('action', 'updated');
    $created = $entries->firstWhere('action', 'created');
    $body = json_encode($entries);

    expect($update['old_values'])->toMatchArray(['address' => '[hidden]', 'phone' => '[hidden]'])
        ->and($update['new_values'])->toMatchArray(['address' => '[hidden]', 'phone' => '[hidden]'])
        ->and($created['new_values']['national_id_number'])->toBe('[hidden]')
        ->and($created['new_values']['id'] ?? $created['new_values']['department_id'])->not->toBe('[hidden]') // ids stay visible
        ->and($body)->not->toContain('Baghdad')
        ->and($body)->not->toContain('199912345678');

    Sanctum::actingAs($hr);
    $update = collect($this->getJson("/api/v1/audit-logs?subject_id={$employee->id}&per_page=100")->json('data'))->firstWhere('action', 'updated');
    expect($update['old_values'])->toMatchArray(['address' => 'Street 9, Baghdad'])
        ->and($update['new_values'])->toMatchArray(['address' => 'Street 10, Erbil']);
});

it('also hides case outcomes, leave types and names from non-HR viewers (V21)', function () {
    $admin = tap(User::factory()->create())->assignRole('system_admin');
    $hr = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']);
    $subject = User::factory()->create(['name' => 'Private Person']);

    app(AuditLogger::class)->record(AuditAction::Updated, $subject,
        old: ['proposed_level' => null, 'status' => 'proposed'],
        new: ['proposed_level' => 'final_warning', 'decision' => 'approved', 'leave_type_id' => 'sick-type', 'name' => 'Private Person', 'status' => 'approved'],
    );

    Sanctum::actingAs($admin);
    $entry = collect($this->getJson("/api/v1/audit-logs?subject_id={$subject->id}")->assertOk()->json('data'))->first();
    expect(collect($entry['new_values'])->sortKeys()->all())
        ->toBe(['decision' => '[hidden]', 'leave_type_id' => '[hidden]', 'name' => '[hidden]', 'proposed_level' => '[hidden]', 'status' => 'approved']);

    Sanctum::actingAs($hr);
    $entry = collect($this->getJson("/api/v1/audit-logs?subject_id={$subject->id}")->json('data'))->first();
    expect($entry['new_values']['proposed_level'])->toBe('final_warning');
});

it('hides medical document types, the restricted flag, punch times and fingerprint ids from non-HR viewers (review fix)', function () {
    $medical = DocumentType::factory()->create();
    $plain = DocumentType::factory()->create();
    LeaveType::factory()->create(['attachment_document_type_id' => $medical->id, 'attachment_restricted' => true]);
    $subject = User::factory()->create();

    app(AuditLogger::class)->record(AuditAction::Created, $subject, new: [
        'document_type_id' => $medical->id, 'restricted' => true, 'punched_at' => '2026-11-21 07:58:00', 'fingerprint_id' => '00042',
    ]);
    app(AuditLogger::class)->record(AuditAction::Updated, $subject, new: ['document_type_id' => $plain->id]);

    Sanctum::actingAs(tap(User::factory()->create())->assignRole('system_admin'));
    $entries = collect($this->getJson("/api/v1/audit-logs?subject_id={$subject->id}")->assertOk()->json('data'));

    expect(collect($entries->firstWhere('action', 'created')['new_values'])->sortKeys()->all())->toBe([
        'document_type_id' => '[hidden]', 'fingerprint_id' => '[hidden]', 'punched_at' => '[hidden]', 'restricted' => '[hidden]',
    ])->and($entries->firstWhere('action', 'updated')['new_values'])->toBe(['document_type_id' => $plain->id]);

    Sanctum::actingAs(tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']));
    expect(collect($this->getJson("/api/v1/audit-logs?subject_id={$subject->id}")->json('data'))->firstWhere('action', 'created')['new_values']['document_type_id'])->toBe($medical->id);
});
