<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\PasswordResetRequest;
use Modules\Identity\Models\User;
use Modules\Notifications\Notifications\InAppNotification;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(fn () => $this->seed(RolesAndPermissionsSeeder::class));

it('lets hr issue a temporary password for a BRAND-NEW employee account (H-01: never logged in)', function () {
    Sanctum::actingAs(tap(User::factory()->create())->assignRole('hr'));
    $target = User::factory()->forEmployee()->mustChangePassword()->create();
    $target->createToken('a');

    $response = $this->postJson("/api/v1/users/{$target->id}/temporary-password")
        ->assertOk()
        ->assertJsonPath('data.user.id', $target->id)
        ->assertJsonPath('data.user.must_change_password', false); // V36: no forced change

    $password = $response->json('data.temporary_password');
    $target->refresh();

    expect(Hash::check($password, $target->password))->toBeTrue()
        ->and($target->must_change_password)->toBeFalse()
        ->and($target->tokens()->count())->toBe(0)
        ->and(AuditLog::query()->where('action', AuditAction::TemporaryPasswordIssued)->sole()->subject_id)->toBe($target->id)
        ->and(json_encode(AuditLog::all()->toArray()))->not->toContain($password);
});

it('lets system_admin issue a temporary password for an account without an employee', function () {
    Sanctum::actingAs(tap(User::factory()->create())->assignRole('system_admin'));
    $target = User::factory()->mustChangePassword()->create();

    $this->postJson("/api/v1/users/{$target->id}/temporary-password")->assertOk();
});

it('keeps a disabled account disabled', function () {
    Sanctum::actingAs(tap(User::factory()->create())->assignRole('hr'));
    $target = User::factory()->forEmployee()->mustChangePassword()->inactive()->create();

    $this->postJson("/api/v1/users/{$target->id}/temporary-password")->assertOk()->assertJsonPath('data.user.is_active', false);
});

it('forbids hr for accounts without an employee and system_admin for employee accounts', function () {
    $hr = tap(User::factory()->create())->assignRole('hr');
    $admin = tap(User::factory()->create())->assignRole('system_admin');

    Sanctum::actingAs($hr);
    $this->postJson('/api/v1/users/'.User::factory()->create()->id.'/temporary-password')->assertForbidden();

    Sanctum::actingAs($admin);
    $this->postJson('/api/v1/users/'.User::factory()->forEmployee()->create()->id.'/temporary-password')->assertForbidden();
});

it('is forbidden for other roles', function (string $role) {
    Sanctum::actingAs(tap((in_array($role, ['ceo', 'deputy_ceo'], true) ? User::factory()->forEmployee() : User::factory())->create())->assignRole($role));
    $employeeAccount = User::factory()->forEmployee()->create();
    $plainAccount = User::factory()->create();

    $this->postJson("/api/v1/users/{$employeeAccount->id}/temporary-password")->assertForbidden();
    $this->postJson("/api/v1/users/{$plainAccount->id}/temporary-password")->assertForbidden();
})->with(['employee', 'ceo', 'deputy_ceo', 'storekeeper']);

it('returns 404 for an unknown user', function () {
    Sanctum::actingAs(tap(User::factory()->create())->assignRole('hr'));

    $this->postJson('/api/v1/users/0195f2a0-0000-7000-8000-000000000000/temporary-password')->assertNotFound();
});

it('requires authentication', function () {
    $target = User::factory()->create();

    $this->postJson("/api/v1/users/{$target->id}/temporary-password")->assertUnauthorized();
});

it('follows V7 for sensitive accounts: nobody can take over the CEO, the Deputy, HR or the system admin', function () {
    $hr = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']);
    $hr2 = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']);
    $admin = tap(User::factory()->create())->assignRole('system_admin');
    $admin2 = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'system_admin']);
    $ceo = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'ceo']);
    $deputy = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'deputy_ceo']);
    $reset = fn (User $actor, User $target) => $this->actingAs($actor, 'sanctum')->postJson("/api/v1/users/{$target->id}/temporary-password")->status();

    // The H1 takeover paths are closed.
    expect($reset($hr, $ceo))->toBe(403)
        ->and($reset($hr, $admin2))->toBe(403)
        ->and($reset($hr, $hr2))->toBe(403)
        ->and($reset($admin, $deputy))->toBe(403)
        ->and($reset($admin, $admin2))->toBe(403)
        ->and($reset($ceo, $ceo))->toBe(403);

    // V7: the CEO's account by the Deputy, the Deputy's by the CEO, HR / system admin by either.
    // (A reset forces a password change before anything else, so each actor acts before being reset.)
    expect($reset($ceo, $hr2))->toBe(200)
        ->and($reset($deputy, $admin2))->toBe(200)
        ->and($reset($deputy, $ceo))->toBe(200);

    $ceo->refresh()->forceFill(['must_change_password' => false])->save(); // the CEO has set their new password
    expect($reset($ceo, $deputy))->toBe(200);
});

it('tells the CEO and the Deputy CEO when a sensitive account gets a temporary password (V9)', function () {
    $ceo = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'ceo']);
    $deputy = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'deputy_ceo']);
    $hr = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']);
    $staff = User::factory()->forEmployee()->create();

    Sanctum::actingAs($ceo);
    $this->postJson("/api/v1/users/{$hr->id}/temporary-password")->assertOk();
    Sanctum::actingAs($hr);
    $this->postJson("/api/v1/users/{$staff->id}/temporary-password")->assertOk(); // ordinary: no notice

    expect($deputy->notifications()->where('type', 'identity.sensitive_password_issued')->count())->toBe(1)
        ->and($ceo->notifications()->where('type', 'identity.sensitive_password_issued')->count())->toBe(1)
        ->and($hr->notifications()->count())->toBe(0);
});

describe('sensitive accounts never get a readable password (review fix, two-person rule)', function () {
    it('emails a reset link to the account itself instead: 200 {sent: true}, no password, the password unchanged', function () {
        Notification::fake();
        $ceo = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'ceo']);
        $deputy = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'deputy_ceo']);
        $hash = $deputy->password;

        Sanctum::actingAs($ceo);
        $response = $this->postJson("/api/v1/users/{$deputy->id}/temporary-password")->assertOk()->assertExactJson(['data' => ['view' => 'link_sent', 'sent' => true]]);

        expect(json_encode($response->json()))->not->toContain('temporary_password')
            ->and($deputy->fresh()->password)->toBe($hash)
            ->and($deputy->fresh()->must_change_password)->toBeFalse();
        Notification::assertSentTo($deputy, ResetPassword::class);
        Notification::assertNotSentTo($ceo, ResetPassword::class);
    });

    it('turns a no-email account\'s reset into a pending request for the CEO / Deputy (H-01 B); a brand-new account still gets a password', function () {
        Notification::fake();
        $ceo = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'ceo']);
        $deputy = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'deputy_ceo']);
        $hr = tap(User::factory()->forEmployee()->create(['email' => null]))->assignRole(['employee', 'hr']);
        $brandNew = tap(User::factory()->forEmployee()->mustChangePassword()->create())->assignRole('employee');
        $staff = tap(User::factory()->forEmployee()->create(['email' => null, 'last_login_at' => now()->subDay()]))->assignRole('employee');
        $staff->createToken('web');

        // H-29: a SENSITIVE account without an email is refused (its email is set on the server), no request row.
        Sanctum::actingAs($ceo);
        $this->postJson("/api/v1/users/{$hr->id}/temporary-password")
            ->assertUnprocessable()->assertJsonPath('errors.user.0', __('identity.sensitive_needs_email'));
        expect(PasswordResetRequest::query()->where('user_id', $hr->id)->exists())->toBeFalse();

        // An ordinary used account without an email: HR submits; approval revokes its sessions; the holder is told.
        $hrManager = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']);
        Sanctum::actingAs($hrManager);
        $id = $this->postJson("/api/v1/users/{$staff->id}/temporary-password")->assertStatus(202)->json('data.id');
        $this->postJson("/api/v1/users/{$staff->id}/temporary-password")->assertUnprocessable(); // one pending per account
        $this->postJson("/api/v1/password-reset-requests/{$id}/approve")->assertForbidden(); // HR never approves
        Sanctum::actingAs($ceo);
        $approved = $this->postJson("/api/v1/password-reset-requests/{$id}/approve")->assertOk();
        expect((string) $approved->headers->get('Cache-Control'))->toContain('no-store');
        $password = $approved->json('data.temporary_password');
        expect(Hash::check($password, $staff->fresh()->password))->toBeTrue()
            ->and($staff->fresh()->must_change_password)->toBeFalse() // V36: no forced change
            ->and($staff->tokens()->count())->toBe(0)
            ->and(json_encode(AuditLog::all()->toArray()))->not->toContain($password)
            ->and(json_encode(DB::table('notifications')->get()))->not->toContain($password);
        Notification::assertSentTo($staff, InAppNotification::class,
            fn ($n): bool => $n->message->kind === 'identity.temporary_password_issued');

        Sanctum::actingAs($hrManager);
        expect($this->postJson("/api/v1/users/{$brandNew->id}/temporary-password")->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')->json('data.temporary_password'))->toBeString();
    });

    it('lets the requester cancel, the CEO / Deputy reject (note required), and lists requests to them only', function () {
        $ceo = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'ceo']);
        $hrManager = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']);
        $staff = tap(User::factory()->forEmployee()->create(['email' => null, 'last_login_at' => now()->subDay()]))->assignRole('employee');
        $other = tap(User::factory()->forEmployee()->create())->assignRole('employee');

        Sanctum::actingAs($hrManager);
        $id = $this->postJson("/api/v1/users/{$staff->id}/temporary-password")->assertStatus(202)->json('data.id');

        Sanctum::actingAs($other);
        $this->getJson('/api/v1/password-reset-requests')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("/api/v1/password-reset-requests/{$id}/approve")->assertNotFound();
        Sanctum::actingAs($staff);
        $this->postJson("/api/v1/password-reset-requests/{$id}/cancel")->assertNotFound(); // never about yourself

        Sanctum::actingAs($ceo);
        $this->getJson('/api/v1/password-reset-requests?status=pending')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson("/api/v1/password-reset-requests/{$id}/reject")->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->postJson("/api/v1/password-reset-requests/{$id}/cancel")->assertForbidden();
        $this->postJson("/api/v1/password-reset-requests/{$id}/reject", ['note' => 'Ask in person'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->postJson("/api/v1/password-reset-requests/{$id}/approve")->assertUnprocessable(); // decided

        Sanctum::actingAs($hrManager);
        $id2 = $this->postJson("/api/v1/users/{$staff->id}/temporary-password")->assertStatus(202)->json('data.id');
        $this->postJson("/api/v1/password-reset-requests/{$id2}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
    });
});

it('re-checks H-29 at approval: a pending reset is refused once its account became sensitive, and a sensitive grant cancels it', function () {
    $ceo = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'ceo']);
    $deputy = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'deputy_ceo']);
    $hr = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']);
    $staff = tap(User::factory()->forEmployee()->create(['email' => null, 'last_login_at' => now()->subDay()]))->assignRole('employee');

    Sanctum::actingAs($hr);
    $id = $this->postJson("/api/v1/users/{$staff->id}/temporary-password")->assertStatus(202)->json('data.id');

    // A role that arrives without the grant code (e.g. a data fix): the approval itself refuses.
    $staff->assignRole('hr');
    Sanctum::actingAs($deputy);
    $this->postJson("/api/v1/password-reset-requests/{$id}/approve")
        ->assertUnprocessable()->assertJsonPath('errors.request.0', __('identity.sensitive_needs_email'))
        ->assertJsonMissingPath('data.temporary_password');

    // Through the grant code: the pending request is cancelled outright.
    $staff->removeRole('hr');
    $other = tap(User::factory()->forEmployee()->create(['email' => null, 'last_login_at' => now()->subDay()]))->assignRole('employee');
    Sanctum::actingAs($hr);
    $id2 = $this->postJson("/api/v1/users/{$other->id}/temporary-password")->assertStatus(202)->json('data.id');
    Sanctum::actingAs($ceo);
    $this->putJson("/api/v1/users/{$other->id}/roles", ['roles' => ['employee', 'hr']])->assertOk();
    expect(PasswordResetRequest::query()->findOrFail($id2)->status->value)->toBe('cancelled');
});

it('M-1: reset-request notices to the seat holders carry no request id (they link to the list)', function () {
    $this->travelTo('2026-11-22 10:00:00');
    $w = CoreWorld::build();
    $account = tap(User::factory()->forEmployee(Employee::factory()->inDepartment($w->it)->create(['email' => null]))->create(['last_login_at' => now()->subDay()]))->assignRole('employee');

    Sanctum::actingAs($w->hr);
    $id = $this->postJson("/api/v1/users/{$account->id}/temporary-password")->assertStatus(202)->json('data.id');

    $row = DB::table('notifications')->where('notifiable_id', $w->ceo->id)->where('data', 'like', '%reset_request_requested%')->sole();
    expect($row->data)->not->toContain($id)->toContain('/password-reset-requests');
});
