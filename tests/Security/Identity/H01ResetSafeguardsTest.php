<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC (Phase 2). Owner decisions on the no-email reset flow (§6.3, DECIDED) and gap G-44.
 *
 * Decision 2: a no-email reset where BOTH seat holders are parties to open complaints of that employee is refused:
 *   422, message "… contact management directly" (English, Accept-Language: en), at the request or at the approval.
 * G-44 (High): adding a FIRST email to an account that has EVER logged in bypasses G-41 (HR adds an address it controls,
 *   confirms it itself, then sends a reset link). Owner rule: it goes through the same two-person approval as a no-email
 *   reset (the CEO or the Deputy, never a party to an open complaint of that employee, never the subject); after the
 *   approval the normal G-41 confirmation of the new address follows. An account that never logged in gets a first email
 *   normally.
 *   CONTRACT: PATCH /employees/{id} {email} on such an account → 202 {data: {id, kind: "first_email", status: "pending"}}
 *   (a pending password_reset_requests row); the login email stays unset and NOTHING is mailed to the new address;
 *   approval through POST /password-reset-requests/{id}/approve (same party rules) then mails the G-41 confirmation to
 *   the new address (the login email still stays unset until it is confirmed).
 * Written from SECURITY_AUDIT.md only (owner independence rule): observables are HEAD columns, HTTP status and the
 *   notification mail routes, never worker internals.
 * Decision 3: the one-time password is never stored (hash only), never in logs, queued job payloads, failed_jobs,
 *   notifications or audit values; shown ONCE in the approve response with Cache-Control: no-store; the audit records
 *   only who requested, who approved, when and for whom.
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

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();

    $employee = Employee::factory()->inDepartment($this->w->it)->create(['email' => null, 'employee_number' => 'NOMAIL-2']);
    $this->victim = tap(User::factory()->forEmployee($employee)->create())->assignRole('employee')->refresh();
    $this->victim->forceFill(['last_login_at' => now()->subDays(3)])->save(); // a used account
});

/** HR requests the no-email reset; returns the HTTP response. */
function h01sRequest($test, User $hr, User $target)
{
    Sanctum::actingAs($hr);

    return $test->withHeader('Accept-Language', 'en')->postJson("/api/v1/users/{$target->id}/temporary-password");
}

it('Decision 2: a no-email reset is refused when BOTH seat holders are parties ("contact management directly")', function () {
    CoreWorld::file($this->victim, [$this->w->ceo]);                    // the CEO is accused (handled by the Deputy)
    $this->w->ops->update(['manager_employee_id' => $this->w->deputy->employee_id]);
    CoreWorld::file($this->victim, [$this->w->ops]);                    // a department the Deputy manages is accused

    $r = h01sRequest($this, $this->w->hr, $this->victim);
    $refusals = [];
    if ($r->status() === 422) {
        $refusals[] = $r;
    } elseif ($r->status() === 202) {
        foreach ([$this->w->ceo, $this->w->deputy] as $approver) {
            Sanctum::actingAs($approver);
            $refusals[] = $this->withHeader('Accept-Language', 'en')->postJson('/api/v1/password-reset-requests/'.$r->json('data.id').'/approve');
        }
    }

    expect($refusals)->not->toBeEmpty('Decision 2: the request answered '.$r->status());
    foreach ($refusals as $refusal) {
        expect($refusal->status())->toBe(422)
            ->and(strtolower((string) $refusal->getContent()))->toContain('contact management directly');
    }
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
    CoreWorld::file($this->victim, [$this->w->ceo]); // the CEO is a party
    Sanctum::actingAs($this->w->hr);
    $pending = $this->patchJson("/api/v1/employees/{$this->victim->employee_id}", ['email' => 'new-box@company.test']);
    expect($pending->json('data.kind'))->toBe('first_email', 'G-44: no pending first-email request was created');
    $id = $pending->json('data.id');

    Sanctum::actingAs($this->w->ceo);
    $this->postJson("/api/v1/password-reset-requests/{$id}/approve")->assertForbidden();

    Notification::fake();
    Sanctum::actingAs($this->w->deputy);
    $this->postJson("/api/v1/password-reset-requests/{$id}/approve")->assertOk();
    expect($this->victim->fresh()->email)->toBeNull('G-44: the approved address went live without the G-41 confirmation')
        ->and(h01sMailedTo('new-box@company.test'))->toBeGreaterThan(0, 'G-44: no confirmation was mailed to the new address after the approval');
});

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
