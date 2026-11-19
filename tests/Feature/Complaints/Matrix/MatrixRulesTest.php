<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Complaints\Actions\CreateComplaintDelegation;
use Modules\Complaints\Actions\FileComplaint;
use Modules\Complaints\Actions\RaiseComplaintLevel;
use Modules\Complaints\Actions\RevokeComplaintDelegation;
use Modules\Complaints\Contracts\ComplaintVisibility;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\ComplaintPartyType;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Models\ComplaintDelegation;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Shared\Services\Settings;

require_once __DIR__.'/MatrixDataset.php';
require_once __DIR__.'/MatrixHelpers.php';

/*
| The rules that sit on top of the matrix cells (worker 4): U1–U5 edge cases, raises, delegations, the auditor as
| a party, the deputy CEO, the role-grant bypass (A23), 404-not-403 (A22) and the general audit log.
*/

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->travelTo('2026-11-22 10:00:00');
    $this->org = cmxOrg();
    $this->u = $this->org['users'];
    $this->visibility = app(ComplaintVisibility::class);
});

function cmxFile(array $u, string $complainant, ComplaintLevel $level, string $accused): Complaint
{
    return app(FileComplaint::class)->handle($u[$complainant], $level, [['type' => ComplaintPartyType::Employee, 'id' => (string) $u[$accused]->employee_id]], 'Subject', 'Description');
}

it('takes everything away from the earlier handlers at once when the level is raised', function () {
    $complaint = cmxScenario($this->org, 'C', 'open'); // Admin & HR pool
    cmxActingAs($this->u['H1']);
    $this->getJson("/api/v1/complaints/{$complaint->id}")->assertOk();
    expect(DB::table('notifications')->where('notifiable_id', $this->u['H1']->id)->whereRaw("data->>'subject_id' = ?", [$complaint->id])->count())->toBeGreaterThan(0);

    app(RaiseComplaintLevel::class)->handle($complaint->refresh(), $this->u['P'], ComplaintLevel::VeryConfidential);

    foreach (['H1', 'A1', 'DIR'] as $key) {
        cmxActingAs($this->u[$key]);
        $this->getJson("/api/v1/complaints/{$complaint->id}")->assertNotFound();
        $this->getJson("/api/v1/complaints/{$complaint->id}/messages")->assertNotFound();
        $this->getJson("/api/v1/complaints/{$complaint->id}/access-log")->assertNotFound();
        $this->getJson('/api/v1/complaints/dashboard')->assertJsonPath('data.handling.open', 0);
        expect(DB::table('notifications')->where('notifiable_id', $this->u[$key]->id)->whereRaw("data->>'subject_id' = ?", [$complaint->id])->count())->toBe(0, $key);
    }

    expect($this->visibility->viewerRole($this->u['CEO'], $complaint->refresh()))->toBe(ViewerRole::Handler)
        ->and(DB::table('notifications')->where('notifiable_id', $this->u['CEO']->id)->whereRaw("data->>'subject_id' = ?", [$complaint->id])->count())->toBeGreaterThan(0);
});

it('ends a CEO delegate\'s access when the delegation is revoked or expires', function () {
    $complaint = cmxScenario($this->org, 'VC', 'open');
    expect($this->visibility->canSee($this->u['CD'], $complaint))->toBeTrue();

    $delegation = ComplaintDelegation::query()->where('delegate_user_id', $this->u['CD']->id)->sole();
    app(RevokeComplaintDelegation::class)->handle($delegation, $this->u['CEO']);
    expect($this->visibility->canSee($this->u['CD'], $complaint))->toBeFalse();

    // The owner's delegate (still active) loses access once the dates pass.
    $ow = cmxScenario($this->org, 'OW', 'open');
    expect($this->visibility->canSee($this->u['OD'], $ow))->toBeTrue();
    $this->travelTo(now()->addMonths(4));
    expect($this->visibility->canSee($this->u['OD'], $ow))->toBeFalse();
});

it('treats the deputy CEO as accused like any party: very confidential, and hidden even as a CEO delegate', function () {
    app(CreateComplaintDelegation::class)->handle($this->u['CEO'], ComplaintChannel::Ceo, $this->u['DEP'], now()->addMonths(4), now()->addMonths(5));
    $complaint = cmxFile($this->u, 'P', ComplaintLevel::Normal, 'DEP');

    expect($complaint->level)->toBe(ComplaintLevel::VeryConfidential);
    $this->travelTo(now()->addMonths(4)->addDay());
    expect($this->visibility->canSee($this->u['DEP'], $complaint))->toBeFalse();
});

it('gives an auditor who complains the complainant view only, and leaves their complaints out of the counts', function () {
    $own = cmxFile($this->u, 'AU', ComplaintLevel::Confidential, 'X');
    $against = cmxFile($this->u, 'P', ComplaintLevel::Confidential, 'AU');

    expect($this->visibility->viewerRole($this->u['AU'], $own))->toBe(ViewerRole::Complainant)
        ->and($this->visibility->canSee($this->u['AU'], $against))->toBeFalse();

    cmxActingAs($this->u['AU']);
    $this->getJson('/api/v1/complaints/stats/auditor?year=2026&month=11')
        ->assertOk()
        ->assertJsonPath('data.confidential.count', 0)
        ->assertJsonPath('data.confidential.display', '0');
});

it('never lets a role editor promote itself into complaint access (A23)', function (string $role) {
    cmxActingAs($this->u['SA']);
    $status = $this->putJson("/api/v1/users/{$this->u['SA']->id}/roles", ['roles' => ['employee', 'system_admin', $role]])->status();

    expect($status)->toBeIn([403, 422]);

    expect($this->u['SA']->fresh()?->hasRole($role))->toBeFalse();
})->with(['hr' => ['hr'], 'administration' => ['administration'], 'ceo' => ['ceo'], 'deputy_ceo' => ['deputy_ceo'], 'owner' => ['owner']]);

it('answers 404, never 403, on every complaint surface for a hidden complaint (A22)', function () {
    $complaint = cmxScenario($this->org, 'VC', 'open');
    cmxActingAs($this->u['H1']); // Administration & HR never see very confidential complaints

    foreach (['', '/messages', '/attachments', '/access-log'] as $surface) {
        $this->getJson("/api/v1/complaints/{$complaint->id}{$surface}")->assertNotFound();
    }

    $this->postJson("/api/v1/complaints/{$complaint->id}/messages", [])->assertNotFound();
    $this->post("/api/v1/complaints/{$complaint->id}/attachments", [], ['Accept' => 'application/json'])->assertNotFound();
});

it('keeps complaints out of the general audit log read by administration and system_admin', function () {
    $ids = [cmxScenario($this->org, 'C', 'disclosed')->id, cmxScenario($this->org, 'VC', 'closed')->id];

    foreach (['A1', 'SA'] as $key) {
        cmxActingAs($this->u[$key]);
        // (The director appointment is a settings change, rightly audited: only complaint SUBJECTS must not appear.)
        $entries = collect($this->getJson('/api/v1/audit-logs?per_page=100')->assertOk()->json('data'));
        $body = json_encode($entries);

        expect($entries->filter(fn (array $e) => str_contains((string) ($e['subject_type'] ?? ''), 'omplaint'))->all())->toBe([])
            ->and($body)->not->toContain($ids[0])
            ->and($body)->not->toContain($ids[1])
            ->and($body)->not->toContain('Matrix description')
            ->and($body)->not->toContain('Matrix closing note');
    }
});

it('gives system_admin no complaint endpoints at all', function () {
    $complaint = cmxScenario($this->org, 'N', 'open');
    cmxActingAs($this->u['SA']);

    $this->getJson('/api/v1/complaints/stats/auditor?year=2026&month=11')->assertForbidden();
    $this->getJson('/api/v1/complaint-access-logs')->assertForbidden();
    $this->getJson("/api/v1/complaints/{$complaint->id}/access-log")->assertNotFound();
    $this->getJson('/api/v1/complaints/dashboard')->assertOk()->assertJsonPath('data.handling.open', 0);
    expect($this->visibility->visibleTo(Complaint::query(), $this->u['SA'])->count())->toBe(0);
});

/*
| Accusing a whole DEPARTMENT (owner decision 2026-11-20): the strictest of the department's own rule and the level
| its current manager would force. Its manager and members are parties (hidden); the complainant is never a party.
*/
it('routes department accusations by the department and its manager', function (string $department, ComplaintLevel $level, string $handler, array $hidden) {
    $complaint = app(FileComplaint::class)->handle(
        $this->u['P'],
        ComplaintLevel::Normal,
        [['type' => ComplaintPartyType::Department, 'id' => $this->org['departments'][$department]->id]],
        'Subject',
        'Description',
    );

    expect($complaint->level)->toBe($level)
        ->and($this->visibility->viewerRole($this->u['P'], $complaint))->toBe(ViewerRole::Complainant)
        ->and($this->visibility->viewerRole($this->u[$handler], $complaint))->toBe(ViewerRole::Handler);

    foreach ($hidden as $key) {
        expect($this->visibility->canSee($this->u[$key], $complaint))->toBeFalse("{$department}: {$key} must not see it");
    }

    cmxActingAs($this->u['P']);
    $this->getJson("/api/v1/complaints/{$complaint->id}")->assertOk();
    $this->getJson("/api/v1/complaints/{$complaint->id}/messages")->assertOk();
})->with([
    // The complainant's own department: its manager is above the complainant → confidential; the colleague is a member.
    'own department' => ['D1', ComplaintLevel::Confidential, 'H1', ['M1', 'Q', 'CEO']],
    // An unrelated department → normal: the complainant's manager handles it; its manager and members are hidden.
    'unrelated department' => ['D2', ComplaintLevel::Normal, 'M1', ['M2', 'X', 'H1', 'CEO']],
    // The flagged Admin & HR department → very confidential → the CEO; its staff never see it.
    'admin & hr department' => ['DH', ComplaintLevel::VeryConfidential, 'CEO', ['MH', 'H1', 'Y', 'A1', 'DIR']],
    // The executive office is managed by the CEO → the owner channel.
    'executive office (CEO)' => ['DE', ComplaintLevel::Owner, 'OWN', ['CEO', 'DEP', 'CD', 'AU', 'H1']],
]);

it('refuses a complaint against the whole company: everyone, the owner included, would be a party', function () {
    expect(fn () => app(FileComplaint::class)->handle(
        $this->u['P'],
        ComplaintLevel::Normal,
        [['type' => ComplaintPartyType::Department, 'id' => $this->org['departments']['D0']->id]],
        'Subject',
        'Description',
    ))->toThrow(ValidationException::class, __('complaints.no_handler'));
});

it('sends a complaint against the whole company to an owner who has no employee record (the usual setup)', function () {
    $owner = User::factory()->create(['employee_id' => null]);
    $owner->assignRole(Role::Owner->value);

    $complaint = app(FileComplaint::class)->handle(
        $this->u['P'],
        ComplaintLevel::Normal,
        [['type' => ComplaintPartyType::Department, 'id' => $this->org['departments']['D0']->id]],
        'Subject',
        'Description',
    );

    expect($this->visibility->viewerRole($owner, $complaint))->toBe(ViewerRole::Handler)
        ->and($this->visibility->viewerRole($this->u['P'], $complaint))->toBe(ViewerRole::Complainant)
        ->and($this->visibility->canSee($this->u['OWN'], $complaint))->toBeFalse() // the employee-owner is a member: a party
        ->and($this->visibility->canSee($this->u['CEO'], $complaint))->toBeFalse()
        ->and($this->visibility->canSee($this->u['H1'], $complaint))->toBeFalse();
});

it('stops a delegate\'s access when the delegator loses the role or the account', function () {
    $complaint = cmxScenario($this->org, 'VC', 'open');
    $ow = cmxScenario($this->org, 'OW', 'open');
    expect($this->visibility->canSee($this->u['CD'], $complaint))->toBeTrue()
        ->and($this->visibility->canSee($this->u['OD'], $ow))->toBeTrue();

    $this->u['CEO']->removeRole(Role::Ceo->value);
    expect($this->visibility->canSee($this->u['CD'], $complaint->refresh()))->toBeFalse();

    $this->u['OWN']->update(['is_active' => false]);
    expect($this->visibility->canSee($this->u['OD'], $ow->refresh()))->toBeFalse();
});

it('tells the Administration pool about an escalated complaint when there is no director to take it', function () {
    app(Settings::class)->set('complaints_escalation_user_id', null);
    $complaint = cmxScenario($this->org, 'N', 'escalated');

    foreach (['H1', 'A1'] as $key) {
        expect(DB::table('notifications')->where('notifiable_id', $this->u[$key]->id)->whereRaw("data->>'subject_id' = ?", [$complaint->id])->count())
            ->toBeGreaterThan(0, $key);
    }

    expect(DB::table('notifications')->where('notifiable_id', $this->u['M1']->id)->whereRaw("data->>'subject_id' = ?", [$complaint->id])->count())->toBe(0)
        ->and(DB::table('notifications')->where('notifiable_id', $this->u['CEO']->id)->whereRaw("data->>'subject_id' = ?", [$complaint->id])->count())->toBe(0);
});
