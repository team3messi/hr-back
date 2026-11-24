<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Modules\Complaints\Contracts\ComplaintVisibility;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\ForcedLevelReason;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Notifications\ComplaintNotifier;
use Modules\Complaints\Services\ComplaintVisibilityService;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    $this->travelTo('2026-11-22 10:00:00'); // Sunday (working day)
    $this->w = CoreWorld::build();
    $this->vis = app(ComplaintVisibility::class);
});

/** @return list<string> ids of the users who handle the complaint */
function handlerIds(Complaint $complaint): array
{
    return array_map(fn ($u) => $u->id, app(ComplaintVisibilityService::class)->handlers($complaint->refresh()));
}

it('routes a complaint against a colleague as normal to the complainant\'s current manager', function () {
    $c = CoreWorld::file($this->w->employee, [$this->w->colleague]);

    expect($c->level)->toBe(ComplaintLevel::Normal)
        ->and($c->minimum_level)->toBe(ComplaintLevel::Normal)
        ->and($c->channel)->toBe(ComplaintChannel::DepartmentManager)
        ->and($c->number)->toMatch('/^CMP-[2-9A-HJ-NP-Z]{4}-[2-9A-HJ-NP-Z]{4}$/')
        ->and($c->routing_department_id)->toBe($this->w->it->id)
        ->and(handlerIds($c))->toBe([$this->w->itManager->id])
        ->and($c->due_at?->toDateString())->toBe('2026-12-03'); // 10 working days (Fridays off): Mon 23 … Thu 3
});

it('forces confidential for a manager with rights over the complainant (direct or up the chain)', function (string $accused) {
    $c = CoreWorld::file($this->w->employee, [$this->w->{$accused}]);

    expect($c->level)->toBe(ComplaintLevel::Confidential)
        ->and($c->channel)->toBe(ComplaintChannel::Hr)
        ->and($c->parties->first()?->forced_reason)->toBe(ForcedLevelReason::ComplainantsManager);
})->with([
    'direct manager' => ['itManager'],
    'manager up the chain' => ['gmManager'],
]);

it('treats an unrelated manager as a colleague (normal)', function () {
    $other = CoreWorld::user($this->w->ops);
    $this->w->ops->update(['manager_employee_id' => $other->employee_id]);

    expect(CoreWorld::file($this->w->employee, [$other])->level)->toBe(ComplaintLevel::Normal);
});

it('forces very confidential for Admin/HR staff and the deputy CEO', function (string $accused, ForcedLevelReason $reason) {
    $c = CoreWorld::file($this->w->employee, [$this->w->{$accused}]);

    expect($c->level)->toBe(ComplaintLevel::VeryConfidential)
        ->and($c->channel)->toBe(ComplaintChannel::Ceo)
        ->and($c->parties->first()?->forced_reason)->toBe($reason)
        ->and(handlerIds($c))->toBe([$this->w->ceo->id]);
})->with([
    'hr role' => ['hr', ForcedLevelReason::AdministrationHrStaff],
    'a second hr member (also the director)' => ['admin', ForcedLevelReason::AdministrationHrStaff],
    'member of an Admin/HR department' => ['hrStaff', ForcedLevelReason::AdministrationHrStaff],
    'deputy CEO' => ['deputy', ForcedLevelReason::DeputyCeo],
]);

it('refuses a new complaint against the CEO (V30); one filed before V30 stays with the Deputy CEO alone (V2)', function () {
    expect(fn () => CoreWorld::file($this->w->employee, [$this->w->ceo]))
        ->toThrow(ValidationException::class, __('complaints.ceo_not_accusable'));
    expect(Complaint::query()->count())->toBe(0);

    $c = CoreWorld::legacyCeoComplaint($this->w->employee, $this->w->ceo);

    expect($c->level)->toBe(ComplaintLevel::CeoAccused)
        ->and($c->channel)->toBe(ComplaintChannel::DeputyCeo)
        ->and(handlerIds($c))->toBe([$this->w->deputy->id])
        ->and($this->vis->viewerRole($this->w->ceo, $c))->toBe(ViewerRole::None)
        ->and($this->vis->viewerRole($this->w->hr, $c))->toBe(ViewerRole::None);
});

it('sends the CEO\'s own complaint against Admin/HR to the Deputy CEO', function () {
    $c = CoreWorld::file($this->w->ceo, [$this->w->hr]);

    expect($c->level)->toBe(ComplaintLevel::CeoAccused)->and(handlerIds($c))->toBe([$this->w->deputy->id]);
});

it('sends a complaint against the Deputy CEO to the CEO; the deputy never sees it', function () {
    $c = CoreWorld::file($this->w->employee, [$this->w->deputy]);

    expect($c->level)->toBe(ComplaintLevel::VeryConfidential)
        ->and($c->channel)->toBe(ComplaintChannel::Ceo)
        ->and(handlerIds($c))->toBe([$this->w->ceo->id])
        ->and($this->vis->viewerRole($this->w->deputy, $c))->toBe(ViewerRole::None);
});

it('refuses a complaint naming both the CEO and the Deputy CEO (V30: the CEO is never accusable)', function () {
    expect(fn () => CoreWorld::file($this->w->employee, [$this->w->ceo, $this->w->deputy]))
        ->toThrow(ValidationException::class, __('complaints.ceo_not_accusable'));
    expect(Complaint::query()->count())->toBe(0);
});

it('forces levels for departments as entities', function (string $department, ComplaintLevel $level) {
    expect(CoreWorld::file($this->w->employee, [$this->w->{$department}])->level)->toBe($level);
})->with([
    'own department' => ['it', ComplaintLevel::Confidential],
    'an ancestor of it' => ['gm', ComplaintLevel::Confidential],
    'the Admin/HR department' => ['hrd', ComplaintLevel::VeryConfidential],
    'an unrelated department' => ['ops', ComplaintLevel::Normal],
]);

it('keeps the strictest level over several accused and over the chosen level', function () {
    expect(CoreWorld::file($this->w->employee, [$this->w->colleague, $this->w->itManager])->level)->toBe(ComplaintLevel::Confidential)
        ->and(CoreWorld::file($this->w->employee, [$this->w->colleague], ComplaintLevel::VeryConfidential)->level)->toBe(ComplaintLevel::VeryConfidential)
        ->and(CoreWorld::file($this->w->employee, [$this->w->hr], ComplaintLevel::Normal)->minimum_level)->toBe(ComplaintLevel::VeryConfidential);
});

it('refuses invalid accused lists', function (string $case, string $key) {
    $w = $this->w;
    $accused = match ($case) {
        'self' => [$w->employee],
        'six' => [$w->colleague, $w->gmManager, $w->opsWorker, $w->hrStaff, $w->deputy, $w->hr],
        'duplicate' => [$w->colleague, $w->colleague],
    };

    expect(fn () => CoreWorld::file($w->employee, $accused))->toThrow(ValidationException::class, __($key, ['max' => 5]));
})->with([
    'self' => ['self', 'complaints.cannot_accuse_self'],
    'more than 5' => ['six', 'complaints.accused_count'],
    'duplicate' => ['duplicate', 'complaints.accused_duplicate'],
]);

it('sends a manager\'s own normal complaint to HR', function () {
    $c = CoreWorld::file($this->w->itManager, [$this->w->employee]);

    expect($c->channel)->toBe(ComplaintChannel::Hr)
        ->and(handlerIds($c))->toEqualCanonicalizing([$this->w->hr->id, $this->w->admin->id]);
});

it('walks up the tree when the department has no usable manager, and goes to HR at the top', function () {
    $this->w->it->update(['manager_employee_id' => null]);
    expect(handlerIds(CoreWorld::file($this->w->employee, [$this->w->colleague])))->toBe([$this->w->gmManager->id]);

    $c = CoreWorld::file($this->w->opsWorker, [$this->w->deputy], ComplaintLevel::Normal);
    expect($c->channel)->toBe(ComplaintChannel::Ceo); // deputy forces VC

    $c = CoreWorld::file($this->w->opsWorker, [CoreWorld::user($this->w->ops)]);
    expect($c->channel)->toBe(ComplaintChannel::Hr); // OPS has no manager at all
});

it('keeps a very confidential complaint WAITING in the CEO channel while the CEO seat is vacant, then the new CEO picks it up (V20)', function (string $vacancy) {
    $vacancy === 'deactivated' ? $this->w->ceo->update(['is_active' => false]) : $this->w->ceo->removeRole('ceo');

    $c = CoreWorld::file($this->w->employee, [$this->w->hr]);

    expect($c->level)->toBe(ComplaintLevel::VeryConfidential)
        ->and($c->channel)->toBe(ComplaintChannel::Ceo)       // never handed to the Deputy CEO
        ->and(handlerIds($c))->toBe([])
        ->and($this->vis->viewerRole($this->w->deputy, $c))->toBe(ViewerRole::None)
        ->and($this->vis->viewerRole($this->w->employee, $c))->toBe(ViewerRole::Complainant);

    $this->w->ceo->removeRole('ceo'); // the seat is released (one CEO at a time)
    $newCeo = CoreWorld::user($this->w->gm, ['ceo']);

    expect(handlerIds($c))->toBe([$newCeo->id])
        ->and($this->vis->viewerRole($newCeo, $c->refresh()))->toBe(ViewerRole::Handler);

    Sanctum::actingAs($newCeo);
    expect(collect($this->getJson('/api/v1/complaints?scope=handling')->assertOk()->json('data'))->pluck('id')->all())->toBe([$c->id]);
})->with(['deactivated', 'role removed']);

it('keeps a complaint against the CEO (filed before V30) WAITING for a Deputy CEO while that seat is vacant (V20)', function () {
    $this->w->deputy->removeRole('deputy_ceo');

    $c = CoreWorld::legacyCeoComplaint($this->w->employee, $this->w->ceo);

    expect($c->level)->toBe(ComplaintLevel::CeoAccused)
        ->and($c->channel)->toBe(ComplaintChannel::DeputyCeo)
        ->and(handlerIds($c))->toBe([])
        ->and($this->vis->viewerRole($this->w->ceo, $c))->toBe(ViewerRole::None);

    $newDeputy = CoreWorld::user($this->w->ops, ['deputy_ceo']);
    expect(handlerIds($c))->toBe([$newDeputy->id]);
});

it('refuses a complaint against the CEO also when the Deputy CEO is accused too, or is the complainant (V30)', function () {
    expect(fn () => CoreWorld::file($this->w->employee, [$this->w->ceo, $this->w->deputy]))->toThrow(ValidationException::class, __('complaints.ceo_not_accusable'))
        ->and(fn () => CoreWorld::file($this->w->deputy, [$this->w->ceo]))->toThrow(ValidationException::class, __('complaints.ceo_not_accusable'));
    expect(Complaint::query()->count())->toBe(0);
});

it('refuses a very confidential complaint the existing CEO can\'t handle (the CEO complains), never handing it to the Deputy', function () {
    expect(fn () => CoreWorld::file($this->w->ceo, [$this->w->deputy]))->toThrow(ValidationException::class, __('complaints.no_handler'));
});

it('keeps a normal complaint WAITING in the HR channel when no HR member can take it, never giving it to an executive (owner #1)', function () {
    foreach ([$this->w->hr, $this->w->admin] as $user) {
        $user->update(['is_active' => false]);
    }
    $this->w->it->update(['manager_employee_id' => null]);
    $this->w->gm->update(['manager_employee_id' => null]);

    $c = CoreWorld::file($this->w->employee, [$this->w->colleague]);

    expect($c->channel)->toBe(ComplaintChannel::Hr)
        ->and(handlerIds($c))->toBe([])
        ->and($this->vis->viewerRole($this->w->deputy, $c))->toBe(ViewerRole::None)
        ->and($this->vis->viewerRole($this->w->ceo, $c))->toBe(ViewerRole::None)
        ->and($this->vis->viewerRole($this->w->employee, $c))->toBe(ViewerRole::Complainant);
});

it('keeps a confidential complaint waiting when the only HR members sit under the accused manager, and alerts only the Deputy CEO, content-free (G-18 / H-12)', function () {
    // The only HR members work in IT; the complaint is against the IT manager (subtree exclusion).
    $this->w->hr->employee?->update(['department_id' => $this->w->it->id]);
    $this->w->admin->employee?->update(['department_id' => $this->w->it->id]);

    $c = CoreWorld::file($this->w->employee, [$this->w->itManager]);

    expect($c->level)->toBe(ComplaintLevel::Confidential)
        ->and($c->channel)->toBe(ComplaintChannel::Hr)
        ->and(handlerIds($c))->toBe([]);

    $alerts = DB::table('notifications')->where('type', 'complaint_unhandled')->get();
    expect($alerts)->toHaveCount(1)
        ->and($alerts->first()->notifiable_id)->toBe($this->w->deputy->id) // never the ineligible HR director
        ->and($alerts->first()->data)->not->toContain('Subject text')
        ->and($alerts->first()->data)->not->toContain($c->id)
        ->and($alerts->first()->data)->not->toContain($c->number)
        ->and(json_decode($alerts->first()->data, true)['url_path'])->toBeNull();

    // Once per complaint, and the Deputy still can't open it.
    app(ComplaintNotifier::class)->alertUnhandled($c->refresh());
    expect(DB::table('notifications')->where('type', 'complaint_unhandled')->count())->toBe(1)
        ->and($this->vis->viewerRole($this->w->deputy, $c))->toBe(ViewerRole::None);
});

it('lets an HR member who gets the role later pick up a waiting complaint, with one notice', function () {
    foreach ([$this->w->hr, $this->w->admin] as $user) {
        $user->update(['is_active' => false]);
    }
    $c = CoreWorld::file($this->w->employee, [$this->w->itManager]);
    expect(handlerIds($c))->toBe([]);

    $newHr = CoreWorld::user($this->w->ops);
    $this->artisan('identity:grant-role', ['email' => $newHr->email, 'role' => 'hr'])->assertSuccessful();

    expect(handlerIds($c))->toBe([$newHr->id])
        ->and(DB::table('notifications')->where('notifiable_id', $newHr->id)->where('type', 'complaint_needs_attention')->count())->toBe(1);
});

it('escalates an overdue complaint into a WAITING HR channel when no HR member is eligible', function () {
    $c = CoreWorld::file($this->w->employee, [$this->w->colleague]); // with the IT manager
    foreach ([$this->w->hr, $this->w->admin] as $user) {
        $user->update(['is_active' => false]);
    }

    $this->travelTo('2026-12-03 10:00:00');
    $this->artisan('complaints:process-overdue')->assertSuccessful();

    $c->refresh();
    expect($c->channel)->toBe(ComplaintChannel::Hr)
        ->and($c->escalated_at)->not->toBeNull()
        ->and($c->handler_user_id)->toBeNull()
        ->and(handlerIds($c))->toBe([])
        ->and($this->vis->viewerRole($this->w->deputy, $c))->toBe(ViewerRole::None);
});

it('never routes a normal complaint to the CEO or the Deputy CEO through the manager chain (HR instead)', function (string $top) {
    $this->w->it->update(['manager_employee_id' => null]);
    $this->w->gm->update(['manager_employee_id' => $this->w->{$top}->employee_id]);

    $c = CoreWorld::file($this->w->employee, [$this->w->colleague]);

    expect($c->level)->toBe(ComplaintLevel::Normal)
        ->and($c->channel)->toBe(ComplaintChannel::Hr)
        ->and(handlerIds($c))->toEqualCanonicalizing([$this->w->hr->id, $this->w->admin->id]);
})->with(['ceo', 'deputy']);

it('keeps hr-role accounts without an employee record out of the HR pool', function () {
    $standIn = tap(User::factory()->create())->assignRole('hr');

    $c = CoreWorld::file($this->w->employee, [$this->w->itManager]); // confidential → HR

    expect(handlerIds($c))->not->toContain($standIn->id)
        ->and($this->vis->viewerRole($standIn, $c))->toBe(ViewerRole::None);
});

it('hides a confidential complaint against a manager from HR staff inside that manager\'s subtree', function () {
    $hrInIt = CoreWorld::user($this->w->it, ['hr']);

    $c = CoreWorld::file($this->w->employee, [$this->w->gmManager]); // the GM manager runs GM → IT

    expect($c->level)->toBe(ComplaintLevel::Confidential)
        ->and(handlerIds($c))->not->toContain($hrInIt->id)
        ->and(handlerIds($c))->toContain($this->w->hr->id)
        ->and($this->vis->viewerRole($hrInIt, $c))->toBe(ViewerRole::None);
});

it('numbers complaints with unique random references that reveal no order or volume (H-19)', function () {
    $numbers = collect(range(1, 6))->map(fn (int $i) => CoreWorld::file($i % 2 ? $this->w->employee : $this->w->colleague, [$i % 2 ? $this->w->colleague : $this->w->employee])->number);

    expect($numbers->unique())->toHaveCount(6)
        ->and($numbers->every(fn (string $n): bool => preg_match('/^CMP-[2-9A-HJ-NP-Z]{4}-[2-9A-HJ-NP-Z]{4}$/', $n) === 1))->toBeTrue();
});

describe('an accused department is never lower than naming its current manager (owner decision)', function () {
    it('refuses a new complaint against the Executive office (run by the CEO, V30); one filed before V30 is with the Deputy CEO', function () {
        $executive = Department::factory()->create(['code' => 'EXEC', 'manager_employee_id' => $this->w->ceo->employee_id]);

        expect(fn () => CoreWorld::file($this->w->employee, [$executive]))
            ->toThrow(ValidationException::class, __('complaints.ceo_not_accusable'));

        $c = CoreWorld::legacyCeoComplaint($this->w->employee, $executive);

        expect($c->level)->toBe(ComplaintLevel::CeoAccused)
            ->and($c->channel)->toBe(ComplaintChannel::DeputyCeo)
            ->and($c->parties->first()?->forced_reason)->toBe(ForcedLevelReason::Ceo)
            ->and(app(ComplaintVisibility::class)->viewerRole($this->w->ceo, $c))->toBe(ViewerRole::None);
    });

    it('raises a department run by Admin/HR staff or the deputy to very confidential', function (string $manager, ForcedLevelReason $reason) {
        $department = Department::factory()->create(['manager_employee_id' => $this->w->{$manager}->employee_id]);

        $c = CoreWorld::file($this->w->employee, [$department]);

        expect($c->level)->toBe(ComplaintLevel::VeryConfidential)->and($c->parties->first()?->forced_reason)->toBe($reason);
    })->with([
        'hr person' => ['hr', ForcedLevelReason::AdministrationHrStaff],
        'deputy CEO' => ['deputy', ForcedLevelReason::DeputyCeo],
    ]);

    it('raises an unrelated department whose manager is above the complainant to confidential', function () {
        $this->w->ops->update(['manager_employee_id' => $this->w->gmManager->employee_id]);

        $c = CoreWorld::file($this->w->employee, [$this->w->ops]);

        expect($c->level)->toBe(ComplaintLevel::Confidential)
            ->and($c->parties->first()?->forced_reason)->toBe(ForcedLevelReason::ComplainantsManager)
            ->and(app(ComplaintVisibility::class)->isParty($this->w->gmManager, $c))->toBeTrue();
    });

    it('keeps an unrelated department with an ordinary manager normal', function () {
        $other = CoreWorld::user($this->w->ops);
        $this->w->ops->update(['manager_employee_id' => $other->employee_id]);

        expect(CoreWorld::file($this->w->employee, [$this->w->ops])->level)->toBe(ComplaintLevel::Normal);
    });
});
