<?php

declare(strict_types=1);

use Modules\Identity\Events\ProtectedRolesChanged;
use Modules\Identity\Models\User;
use Modules\Letters\Models\Warning;

require_once __DIR__.'/LetterHelpers.php';

/*
| V20 in Letters: a case about one executive is decided ONLY by the other seat's active holder (never a warnings.decide
| holder or a delegate); a vacant seat leaves it pending; a newly filled seat hears what waits for it.
*/

beforeEach(function () {
    $this->travelTo('2026-11-21 09:00:00');
    $this->u = ltrOrg();
});

/** A case about $subject, proposed by HR after the response window. */
function seatProposedAbout(array $u, string $subject): string
{
    ltrAs($u['H']);
    $id = test()->postJson('/api/v1/warnings', ['employee_id' => $u[$subject]->employee_id, 'incident_date' => '2026-11-20', 'description' => 'SECRET INCIDENT'])
        ->assertCreated()->json('data.id');
    test()->travelTo('2026-11-26 08:00:00');
    ltrAs($u['H']);
    test()->postJson("/api/v1/warnings/{$id}/propose", ['level' => 'warning', 'proposal_text' => 'x'])->assertOk();
    // V47: HR now issues alone; these seat rules still cover a case left waiting in `proposed` from before.
    Warning::query()->whereKey($id)->update(['status' => 'proposed', 'number' => null, 'decision' => null, 'decided_at' => null]);
    test()->travelTo('2026-11-21 09:00:00');

    return $id;
}

it('a case about the CEO: only the Deputy CEO, not another warnings.decide holder', function () {
    $id = seatProposedAbout($this->u, 'C');

    $other = $this->u['OM'];
    $other->givePermissionTo('warnings.decide');
    ltrAs($other->fresh());
    $this->postJson("/api/v1/warnings/{$id}/decide", ['decision' => 'approved'])->assertForbidden();

    ltrAs($this->u['A']);
    $this->postJson("/api/v1/warnings/{$id}/decide", ['decision' => 'approved'])->assertOk();
});

it('a vacant Deputy seat (holder disabled) leaves a case about the CEO pending: nobody decides it', function () {
    $id = seatProposedAbout($this->u, 'C');
    $this->u['A']->update(['is_active' => false]);
    $this->u['OM']->givePermissionTo('warnings.decide');

    foreach (['C', 'H', 'OM'] as $who) {
        ltrAs($this->u[$who]->fresh());
        expect($this->postJson("/api/v1/warnings/{$id}/decide", ['decision' => 'approved'])->status())->toBeIn([403, 404]);
    }

    expect(Warning::query()->findOrFail($id)->status->value)->toBe('proposed');
});

it('tells a newly seated Deputy CEO, once and without content, how many warnings and CEO letters wait', function () {
    seatProposedAbout($this->u, 'E');   // an ordinary case: the Deputy decides
    seatProposedAbout($this->u, 'C');   // about the CEO: the Deputy decides
    seatProposedAbout($this->u, 'A');   // about the old Deputy: once revoked, an ordinary case for the new Deputy

    // A thank-you letter to the CEO waits for the Deputy's approval.
    ltrAs($this->u['H']);
    $this->postJson('/api/v1/thank-you-letters', ['employee_id' => $this->u['C']->employee_id, 'subject' => 'شكر', 'reason' => 'SECRET REASON'])->assertCreated();

    $this->artisan('identity:revoke-role', ['email' => $this->u['A']->email, 'role' => 'deputy_ceo'])->assertSuccessful();
    $new = $this->u['Q'];
    $this->artisan('identity:grant-role', ['email' => $new->email, 'role' => 'deputy_ceo'])->assertSuccessful();

    $notice = fn (string $kind) => $new->notifications()->where('type', $kind)->get();
    expect($notice('letters.seat_backlog_warnings'))->toHaveCount(1)
        ->and($notice('letters.seat_backlog_warnings')->first()->data['params']['count'])->toBe(3)
        ->and($notice('letters.seat_backlog_thank_you')->first()->data['params']['count'])->toBe(1)
        ->and(json_encode($new->notifications()->get()))->not->toContain('SECRET');

    ProtectedRolesChanged::dispatch($new->id, ['deputy_ceo'], [], null); // replayed: idempotent
    expect($notice('letters.seat_backlog_warnings'))->toHaveCount(1);

    // No backlog → no notice (e.g. an HR grant is not a seat).
    $plain = User::factory()->forEmployee()->create();
    ProtectedRolesChanged::dispatch($plain->id, ['hr'], [], null);
    expect($plain->notifications()->count())->toBe(0);
});
