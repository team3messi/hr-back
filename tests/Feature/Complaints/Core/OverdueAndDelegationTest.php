<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Modules\Complaints\Actions\CloseComplaint;
use Modules\Complaints\Actions\CreateComplaintDelegation;
use Modules\Complaints\Actions\RevokeComplaintDelegation;
use Modules\Complaints\Contracts\ComplaintVisibility;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Enums\ComplaintEvent;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Events\ComplaintOverdue;
use Modules\Complaints\Events\ComplaintRouted;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Services\ComplaintVisibilityService;
use Modules\Identity\Models\User;
use Modules\Shared\Services\Settings;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
    $this->vis = app(ComplaintVisibility::class);
});

it('escalates an overdue normal complaint once, inside HR, to the director; never the CEO', function () {
    $c = CoreWorld::file($this->w->employee, [$this->w->colleague]);

    $this->travelTo('2026-12-03 09:59:00');
    $this->artisan('complaints:process-overdue')->expectsOutput('Escalated: 0, reminded: 0.');

    $this->travelTo('2026-12-03 10:00:00');
    $this->artisan('complaints:process-overdue')->expectsOutput('Escalated: 1, reminded: 0.')->assertSuccessful();
    $this->artisan('complaints:process-overdue')->expectsOutput('Escalated: 0, reminded: 0.');

    $c->refresh();
    expect($c->channel)->toBe(ComplaintChannel::Hr)
        ->and($c->handler_user_id)->toBe($this->w->admin->id)
        ->and($c->escalated_to_user_id)->toBe($this->w->admin->id)
        ->and($this->vis->viewerRole($this->w->itManager, $c))->toBe(ViewerRole::None)
        ->and($this->vis->viewerRole($this->w->hr, $c))->toBe(ViewerRole::Handler)
        ->and($this->vis->viewerRole($this->w->ceo, $c))->toBe(ViewerRole::None);
});

it('only reminds the handlers of an overdue very confidential complaint', function () {
    $c = CoreWorld::file($this->w->employee, [$this->w->hr]);

    $this->travelTo('2026-12-10 10:00:00');
    $this->artisan('complaints:process-overdue')->expectsOutput('Escalated: 0, reminded: 1.');
    $this->artisan('complaints:process-overdue')->expectsOutput('Escalated: 0, reminded: 0.');

    expect($c->refresh()->channel)->toBe(ComplaintChannel::Ceo)->and($c->reminded_at)->not->toBeNull();
});

it('ignores closed complaints', function () {
    $c = CoreWorld::file($this->w->employee, [$this->w->colleague]);
    app(CloseComplaint::class)->handle($c, $this->w->itManager, 'Done');

    $this->travelTo('2026-12-30 10:00:00');
    $this->artisan('complaints:process-overdue')->expectsOutput('Escalated: 0, reminded: 0.');
});

it('lets the CEO record a delegate who then handles very confidential complaints until revoked', function () {
    $delegate = CoreWorld::user($this->w->gm);
    $c = CoreWorld::file($this->w->employee, [$this->w->hr]);

    expect($this->vis->viewerRole($delegate, $c))->toBe(ViewerRole::None);

    $delegation = app(CreateComplaintDelegation::class)->handle($this->w->ceo, ComplaintChannel::Ceo, $delegate, now(), now()->addDays(5), 'Travel');
    expect($this->vis->viewerRole($delegate, $c))->toBe(ViewerRole::Handler);

    app(RevokeComplaintDelegation::class)->handle($delegation, $this->w->ceo);
    expect($this->vis->viewerRole($delegate, $c))->toBe(ViewerRole::None);
});

it('never lets a delegate see a complaint where they are accused', function () {
    $delegate = CoreWorld::user($this->w->gm);
    app(CreateComplaintDelegation::class)->handle($this->w->ceo, ComplaintChannel::Ceo, $delegate, now(), now()->addDays(5));
    $c = CoreWorld::file($this->w->employee, [$delegate, $this->w->hr]); // very confidential, the delegate accused

    expect($this->vis->viewerRole($delegate, $c))->toBe(ViewerRole::None)
        ->and($this->vis->viewerRole($this->w->ceo, $c))->toBe(ViewerRole::Handler);
});

it('refuses a complaint delegation to the Deputy CEO (V20: the two seats stay separate)', function () {
    expect(fn () => app(CreateComplaintDelegation::class)->handle($this->w->ceo, ComplaintChannel::Ceo, $this->w->deputy, now(), now()->addDays(5)))
        ->toThrow(ValidationException::class, __('complaints.delegate_deputy'));

    Sanctum::actingAs($this->w->ceo);
    $this->postJson('/api/v1/complaint-delegations', ['channel' => 'ceo', 'delegate_user_id' => $this->w->deputy->id, 'starts_on' => '2026-11-22', 'ends_on' => '2026-11-30'])
        ->assertUnprocessable()->assertJsonValidationErrors('delegate_user_id');
});

it('ignores a delegation whose delegate later became the Deputy CEO', function () {
    $delegate = CoreWorld::user($this->w->gm);
    app(CreateComplaintDelegation::class)->handle($this->w->ceo, ComplaintChannel::Ceo, $delegate, now(), now()->addDays(5));
    $c = CoreWorld::file($this->w->employee, [$this->w->hr]);
    expect($this->vis->viewerRole($delegate, $c))->toBe(ViewerRole::Handler);

    $this->w->deputy->removeRole('deputy_ceo');
    $delegate->assignRole('deputy_ceo');

    expect($this->vis->viewerRole($delegate->refresh(), $c->refresh()))->toBe(ViewerRole::None);
});

it('never lets a CEO delegate handle a complaint against the Deputy CEO (a cross-check is never delegated)', function () {
    $delegate = CoreWorld::user($this->w->gm);
    app(CreateComplaintDelegation::class)->handle($this->w->ceo, ComplaintChannel::Ceo, $delegate, now(), now()->addDays(5));

    $againstDeputy = CoreWorld::file($this->w->employee, [$this->w->deputy]);
    $ordinary = CoreWorld::file($this->w->employee, [$this->w->hr]);

    expect($this->vis->viewerRole($this->w->ceo, $againstDeputy))->toBe(ViewerRole::Handler)
        ->and($this->vis->viewerRole($delegate, $againstDeputy))->toBe(ViewerRole::None)
        ->and($this->vis->viewerRole($delegate, $ordinary))->toBe(ViewerRole::Handler);

    Sanctum::actingAs($delegate);
    expect(collect($this->getJson('/api/v1/complaints')->assertOk()->json('data'))->pluck('id')->all())->toBe([$ordinary->id]);
});

it('never delegates complaints against the CEO: only the CEO channel can be delegated (Phase 9)', function () {
    foreach (['deputy_ceo', 'owner'] as $channel) {
        Sanctum::actingAs($this->w->deputy);
        $this->postJson('/api/v1/complaint-delegations', ['channel' => $channel, 'delegate_user_id' => $this->w->opsWorker->id, 'starts_on' => '2026-11-22', 'ends_on' => '2026-11-30'])
            ->assertForbidden(); // only the CEO records delegations

        Sanctum::actingAs($this->w->ceo);
        $this->postJson('/api/v1/complaint-delegations', ['channel' => $channel, 'delegate_user_id' => $this->w->opsWorker->id, 'starts_on' => '2026-11-22', 'ends_on' => '2026-11-30'])
            ->assertUnprocessable()->assertJsonValidationErrors('channel');
    }

    expect(fn () => app(CreateComplaintDelegation::class)->handle($this->w->ceo, ComplaintChannel::DeputyCeo, $this->w->opsWorker, now(), now()))
        ->toThrow(ValidationException::class, __('complaints.delegation_channel'));

    // A CEO delegate never reaches complaints against the CEO (Deputy CEO channel).
    app(CreateComplaintDelegation::class)->handle($this->w->ceo, ComplaintChannel::Ceo, $this->w->opsWorker, now(), now()->addDays(30));
    $c = CoreWorld::file($this->w->employee, [$this->w->ceo]);
    expect($this->vis->viewerRole($this->w->opsWorker, $c))->toBe(ViewerRole::None);
});

it('can no longer hold an owner-channel delegation (Phase 9 + G-19 constraints)', function () {
    // Owner rows had to be revoked (Phase 9); a revoked GRANT row cannot exist since G-19 (revocations are own rows).
    foreach ([null, now()] as $revokedAt) {
        expect(fn () => DB::transaction(fn () => DB::table('complaint_delegations')->insert([
            'id' => (string) Str::uuid7(), 'channel' => 'owner', 'delegator_user_id' => $this->w->ceo->id, 'delegate_user_id' => $this->w->opsWorker->id,
            'starts_on' => '2026-11-01', 'ends_on' => '2026-12-31', 'revoked_at' => $revokedAt, 'revoked_by_user_id' => $revokedAt === null ? null : $this->w->ceo->id,
            'created_at' => now(), 'updated_at' => now(),
        ])))->toThrow(QueryException::class);
    }

    Sanctum::actingAs($this->w->opsWorker);
    $this->getJson('/api/v1/complaint-delegations')->assertOk()->assertJsonCount(0, 'data');
});

it('lets only the CEO create delegations, for the CEO channel', function () {
    expect(fn () => app(CreateComplaintDelegation::class)->handle($this->w->hr, ComplaintChannel::Ceo, $this->w->colleague, now(), now()))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(CreateComplaintDelegation::class)->handle($this->w->deputy, ComplaintChannel::Ceo, $this->w->colleague, now(), now()))
        ->toThrow(AuthorizationException::class);

    Sanctum::actingAs($this->w->hr);
    $this->postJson('/api/v1/complaint-delegations', [])->assertForbidden();

    Sanctum::actingAs($this->w->ceo);
    $this->postJson('/api/v1/complaint-delegations', [
        'channel' => 'ceo', 'delegate_user_id' => $this->w->gmManager->id, 'starts_on' => '2026-11-22', 'ends_on' => '2026-11-30',
    ])->assertCreated()->assertJsonPath('data.is_active', true);

    $this->postJson('/api/v1/complaint-delegations', [
        'channel' => 'ceo', 'delegate_user_id' => $this->w->gmManager->id, 'starts_on' => '2026-11-25', 'ends_on' => '2026-12-05',
    ])->assertUnprocessable();

    Sanctum::actingAs($this->w->colleague);
    $this->getJson('/api/v1/complaint-delegations')->assertOk()->assertJsonCount(0, 'data');
});

it('hides other people\'s delegations (404 on revoke)', function () {
    $d = app(CreateComplaintDelegation::class)->handle($this->w->ceo, ComplaintChannel::Ceo, $this->w->gmManager, now(), now()->addDays(2));

    Sanctum::actingAs($this->w->hr);
    $this->postJson("/api/v1/complaint-delegations/{$d->id}/revoke")->assertNotFound();

    Sanctum::actingAs($this->w->gmManager); // the delegate may see it, not revoke it
    $this->postJson("/api/v1/complaint-delegations/{$d->id}/revoke")->assertForbidden();
});

it('can never delete a complaint', function () {
    $c = CoreWorld::file($this->w->employee, [$this->w->colleague]);

    // Inside a savepoint, so the failed statement doesn't abort the test's own transaction.
    expect(fn () => DB::transaction(fn () => DB::table('complaints')->where('id', $c->id)->delete()))->toThrow(QueryException::class);
    expect(Complaint::query()->whereKey($c->id)->exists())->toBeTrue();
});

describe('review fixes (slave4)', function () {
    it('never treats the complainant as a party of their own complaint (own department or an ancestor accused)', function (string $department) {
        $c = CoreWorld::file($this->w->employee, [$this->w->{$department}]);

        expect($c->level)->toBe(ComplaintLevel::Confidential)
            ->and($this->vis->isParty($this->w->employee, $c))->toBeFalse()
            ->and($this->vis->viewerRole($this->w->employee, $c))->toBe(ViewerRole::Complainant)
            ->and($this->vis->visibleTo(Complaint::query(), $this->w->employee)->pluck('id')->all())->toBe([$c->id])
            ->and($this->vis->viewerRole($this->w->colleague, $c))->toBe(ViewerRole::None); // other members stay parties
    })->with(['it', 'gm']);

    it('drops a delegate as soon as the delegator loses the ceo role or is deactivated', function (string $how) {
        $delegate = CoreWorld::user($this->w->gm);
        $c = CoreWorld::file($this->w->employee, [$this->w->hr]);
        app(CreateComplaintDelegation::class)->handle($this->w->ceo, ComplaintChannel::Ceo, $delegate, now(), now()->addDays(5));
        expect($this->vis->viewerRole($delegate, $c))->toBe(ViewerRole::Handler);

        $how === 'role' ? $this->w->ceo->removeRole('ceo') : $this->w->ceo->update(['is_active' => false]);

        expect($this->vis->viewerRole($delegate->refresh(), $c->refresh()))->toBe(ViewerRole::None)
            ->and($this->vis->handledBy(Complaint::query(), $delegate)->count())->toBe(0);
    })->with(['role', 'deactivated']);

    it('tells the HR pool about an escalation, and the whole pool when there is no usable director', function (bool $withDirector) {
        Event::fake([ComplaintRouted::class, ComplaintOverdue::class]);

        if (! $withDirector) {
            app(Settings::class)->set('complaints_escalation_user_id', null);
        }

        $c = CoreWorld::file($this->w->employee, [$this->w->colleague]);
        $this->travelTo('2026-12-03 10:00:00');
        $this->artisan('complaints:process-overdue')->expectsOutput('Escalated: 1, reminded: 0.');

        Event::assertDispatched(ComplaintRouted::class, fn ($e) => $e->complaintId === $c->id);

        $recipients = array_map(fn ($u) => $u->id, $this->vis->recipients($c->refresh(), ComplaintEvent::Overdue));
        expect($recipients)->toBe($withDirector ? [$this->w->admin->id] : array_map(fn ($u) => $u->id, app(ComplaintVisibilityService::class)->handlers($c)))
            ->and($recipients)->not->toBe([])
            ->and($recipients)->not->toContain($this->w->ceo->id);
    })->with(['director set' => [true], 'no director' => [false]]);
});

it('refuses CEO delegates without an employee record or inside Administration & HR', function (string $who) {
    $delegate = match ($who) {
        'no employee record' => User::factory()->create(),
        'hr role' => CoreWorld::user($this->w->gm, ['hr']),
        'Admin & HR department member' => $this->w->hrStaff,
        'the director' => $this->w->admin,
    };

    expect(fn () => app(CreateComplaintDelegation::class)->handle($this->w->ceo, ComplaintChannel::Ceo, $delegate, now(), now()->addDays(5)))
        ->toThrow(ValidationException::class, __('complaints.delegate_hr'));
})->with(['no employee record', 'hr role', 'Admin & HR department member', 'the director']);

it('cuts a delegate\'s access at once when they join Administration & HR', function (string $how) {
    $delegate = CoreWorld::user($this->w->gm);
    app(CreateComplaintDelegation::class)->handle($this->w->ceo, ComplaintChannel::Ceo, $delegate, now(), now()->addDays(5));
    $c = CoreWorld::file($this->w->employee, [$this->w->hr]); // very confidential, about HR staff
    expect($this->vis->viewerRole($delegate, $c))->toBe(ViewerRole::Handler);

    $how === 'role' ? $delegate->assignRole('hr') : $delegate->employee?->update(['department_id' => $this->w->hrd->id]);

    expect($this->vis->viewerRole($delegate->refresh(), $c->refresh()))->toBe(ViewerRole::None)
        ->and($this->vis->viewerRole($this->w->ceo, $c))->toBe(ViewerRole::Handler);
})->with(['role', 'moved into the HR department']);

it('lets the CEO handle a complaint against an Admin & HR department their record sits in: a member, not a party (owner #3)', function () {
    $this->w->ceo->employee?->update(['department_id' => $this->w->hrd->id]);

    $c = CoreWorld::file($this->w->employee, [$this->w->hrd]);

    expect($c->level)->toBe(ComplaintLevel::VeryConfidential)
        ->and($this->vis->isParty($this->w->ceo, $c))->toBeFalse()
        ->and($this->vis->viewerRole($this->w->ceo, $c))->toBe(ViewerRole::Handler)
        ->and($this->vis->isParty($this->w->hrStaff, $c))->toBeTrue(); // an ordinary member stays a party
});

it('still makes an executive a party when named, or as a manager in the accused department', function () {
    $c = CoreWorld::file($this->w->employee, [$this->w->gm]); // the GM manager runs GM; the CEO is a GM member

    expect($this->vis->isParty($this->w->ceo, $c))->toBeFalse()
        ->and($this->vis->isParty($this->w->gmManager, $c))->toBeTrue();

    $this->w->it->update(['manager_employee_id' => $this->w->deputy->employee_id]); // the Deputy runs IT, inside GM
    expect($this->vis->isParty($this->w->deputy, $c->refresh()))->toBeTrue();
});
