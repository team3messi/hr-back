<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC: Owner decisions on the no-email reset flow (§6.3, DECIDED) and gap G-44.
 *
 * Decision 2 (SUPERSEDED by the owner, 2026-11-22, M-1 general rule): BOTH seat holders parties (or the other seat
 * vacant) → the request stays pending, invisible (404) to the party seats, and HR sees only "waiting", no reason.
 * G-44 (High): adding a FIRST email to an account that has EVER logged in bypasses G-41 (HR adds an address it controls,
 * confirms it itself, then sends a reset link). Owner rule: it goes through the same two-person approval as a no-email
 * reset (the CEO or the Deputy, never a party to an open complaint of that employee, never the subject); after the
 * approval the normal G-41 confirmation of the new address follows. An account that never logged in gets a first email
 * normally.
 * CONTRACT: PATCH /employees/{id} {email} on such an account → 202 {data: {id, kind: "first_email", status: "pending"}}
 * (a pending password_reset_requests row); the login email stays unset and NOTHING is mailed to the new address;
 * approval through POST /password-reset-requests/{id}/approve (same party rules) then mails the G-41 confirmation to
 * the new address (the login email still stays unset until it is confirmed).
 * Written from docs/security/audit-2026-11.md only (owner independence rule): observables are HEAD columns, HTTP status and the
 * notification mail routes, never implementation internals.
 * Decision 3: the one-time password is never stored (hash only), never in logs, queued job payloads, failed_jobs,
 * notifications or audit values; shown ONCE in the approve response with Cache-Control: no-store; the audit records
 * only who requested, who approved, when and for whom.
 * Tagged tests FAIL on d2b4500; the untagged guard passes.
 */

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

require_once dirname(__DIR__).'/Complaints/LegacyCeoComplaintSupport.php'; // V30 (4): complaints against the CEO filed before V30

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();

    $employee = Employee::factory()->inDepartment($this->w->it)->create(['email' => null, 'employee_number' => 'NOMAIL-2']);
    $this->victim = tap(User::factory()->forEmployee($employee)->create())->assignRole('employee')->refresh();
    $this->victim->forceFill(['last_login_at' => now()->subDays(3)])->save(); // a used account
});

/** HR requests the no-email reset; returns the HTTP response. */
function h01sAssertWaitingWithoutReason($test, string $id): void
{
    Sanctum::actingAs($test->w->hr);
    $row = collect((array) $test->getJson('/api/v1/password-reset-requests')->assertOk()->json('data'))->firstWhere('id', $id);
    expect($row)->not->toBeNull('the HR requester no longer sees the request')
        ->and($row['status'] ?? null)->toBe('pending');
    $text = mb_strtolower((string) json_encode($row, JSON_UNESCAPED_UNICODE));
    foreach (['complaint', 'party', 'شكوى', 'vacant', 'blocked', 'contact management'] as $word) {
        expect(str_contains($text, $word))->toBeFalse("the HR requester sees a reason ({$word})");
    }
}

function h01sRequest($test, User $hr, User $target)
{
    Sanctum::actingAs($hr);

    return $test->withHeader('Accept-Language', 'en')->postJson("/api/v1/users/{$target->id}/temporary-password");
}

it('Decision 2 (superseded by the owner, 2026-11-22): when BOTH seat holders are parties, the request stays pending; HR sees only "waiting", no reason', function () {
    // Owner rule (M-1 general rule, party approver): a refusal must not reveal a hidden record. Both seats parties →
    // invisible to both (404), the request stays pending, and the HR requester sees only that it waits for approval.
    secLegacyCeoComplaint($this->victim, $this->w->ceo);
    $this->w->ops->update(['manager_employee_id' => $this->w->deputy->employee_id]);
    CoreWorld::file($this->victim, [$this->w->ops]);

    $r = h01sRequest($this, $this->w->hr, $this->victim);
    expect($r->status())->toBe(202, 'the request must be accepted as pending, got '.$r->status());
    $id = (string) $r->json('data.id');

    foreach ([$this->w->ceo, $this->w->deputy] as $seat) {
        Sanctum::actingAs($seat);
        $this->postJson("/api/v1/password-reset-requests/{$id}/approve")->assertNotFound();
    }
    h01sAssertWaitingWithoutReason($this, $id);
});

it('Party approver edge: the other seat is vacant → the request stays pending; HR sees only "waiting", no reason', function () {
    secLegacyCeoComplaint($this->victim, $this->w->ceo); // the CEO is a party
    $this->w->deputy->update(['is_active' => false]); // the other seat is vacant

    $r = h01sRequest($this, $this->w->hr, $this->victim);
    expect($r->status())->toBe(202);
    $id = (string) $r->json('data.id');
    Sanctum::actingAs($this->w->ceo);
    $this->postJson("/api/v1/password-reset-requests/{$id}/approve")->assertNotFound();
    h01sAssertWaitingWithoutReason($this, $id);
});

/** Every notification sent (fake) whose MAIL route is $address, whatever the notifiable (user or on-demand). */
function h01sMailedTo(string $address): int
{
    $count = 0;
    foreach (Notification::sentNotifications() as $notifiableClass => $byId) {
        foreach ($byId as $byClass) {
            foreach ($byClass as $sent) {
                foreach ($sent as $entry) {
                    $notifiable = $entry['notifiable'] ?? null;
                    $route = is_object($notifiable) && method_exists($notifiable, 'routeNotificationFor')
                        ? $notifiable->routeNotificationFor('mail', $entry['notification'])
                        : null;
                    $routes = is_array($route) ? array_keys($route) + array_values($route) : [$route];
                    $count += in_array($address, $routes, true) && in_array('mail', (array) ($entry['channels'] ?? []), true) ? 1 : 0;
                }
            }
        }
    }

    return $count;
}

it('G-44: HR adding a first email to a used account does not take effect; nothing is mailed there before an approval', function () {
    Notification::fake();
    Sanctum::actingAs($this->w->hr);
    $r = $this->patchJson("/api/v1/employees/{$this->victim->employee_id}", ['email' => 'hr-box@evil.test']);

    expect($r->status())->toBe(202, 'G-44: expected a pending approval (202), got '.$r->status())
        ->and($r->json('data.kind'))->toBe('first_email')
        ->and($this->victim->fresh()->email)->toBeNull()
        ->and(h01sMailedTo('hr-box@evil.test'))->toBe(0, 'G-44: a mail (confirmation link) went to the HR-controlled address before any approval');
});

it('G-44: a party approver is refused; an eligible approval starts the confirmation of the new address (not applied yet)', function () {
    secLegacyCeoComplaint($this->victim, $this->w->ceo); // the CEO is a party
    Sanctum::actingAs($this->w->hr);
    $pending = $this->patchJson("/api/v1/employees/{$this->victim->employee_id}", ['email' => 'new-box@company.test']);
    expect($pending->json('data.kind'))->toBe('first_email', 'G-44: no pending first-email request was created');
    $id = $pending->json('data.id');

    Sanctum::actingAs($this->w->ceo);
    $this->postJson("/api/v1/password-reset-requests/{$id}/approve")->assertNotFound(); // party approver: invisible (owner, M-1)

    Notification::fake();
    Sanctum::actingAs($this->w->deputy);
    $this->postJson("/api/v1/password-reset-requests/{$id}/approve")->assertOk();
    expect($this->victim->fresh()->email)->toBeNull('G-44: the approved address went live without the G-41 confirmation')
        ->and(h01sMailedTo('new-box@company.test'))->toBeGreaterThan(0, 'G-44: no confirmation was mailed to the new address after the approval');
}); // re-opened by the owner's M-1 rule (party approver → 404)

it('G-44 guard: an account that never logged in gets its first email without an approval request', function () {
    $this->victim->forceFill(['last_login_at' => null])->save();
    Sanctum::actingAs($this->w->hr);

    $this->patchJson("/api/v1/employees/{$this->victim->employee_id}", ['email' => 'first@company.test'])->assertOk();
    expect(DB::table('password_reset_requests')->count())->toBe(0);
})->skip(fn () => ! Schema::hasTable('password_reset_requests'), 'the approval table does not exist on this revision');

it('Decision 3: the approve response carries Cache-Control: no-store', function () {
    $id = h01sRequest($this, $this->w->hr, $this->victim)->json('data.id');
    Sanctum::actingAs($this->w->deputy);

    $r = $this->postJson("/api/v1/password-reset-requests/{$id}/approve")->assertOk();
    expect((string) $r->headers->get('Cache-Control'))->toContain('no-store');
});

it('Decision 3: the one-time password never reaches the database, the queue, notifications or the logs', function () {
    config(['queue.default' => 'database']); // so queued mail / push payloads land in the jobs table
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged): void {
        $logged[] = $e->message.' '.json_encode($e->context);
    });

    $id = h01sRequest($this, $this->w->hr, $this->victim)->json('data.id');
    Sanctum::actingAs($this->w->deputy);
    $plain = (string) $this->postJson("/api/v1/password-reset-requests/{$id}/approve")->assertOk()->json('data.temporary_password');
    expect(strlen($plain))->toBeGreaterThan(5);

    $haystacks = [
        'audit_logs' => DB::table('audit_logs')->get()->toJson(),
        'notifications' => DB::table('notifications')->get()->toJson(),
        'jobs' => DB::table('jobs')->get()->toJson(),
        'failed_jobs' => DB::table('failed_jobs')->get()->toJson(),
        'password_reset_requests' => DB::table('password_reset_requests')->get()->toJson(),
        'users.password' => (string) DB::table('users')->where('id', $this->victim->id)->value('password'),
        'logs' => implode("\n", $logged),
    ];
    foreach ($haystacks as $where => $text) {
        expect(str_contains($text, $plain))->toBeFalse("Decision 3: the one-time password appears in {$where}");
    }
});
