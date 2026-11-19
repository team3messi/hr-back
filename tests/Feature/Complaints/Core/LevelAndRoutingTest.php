<?php

declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use Modules\Complaints\Contracts\ComplaintVisibility;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\ForcedLevelReason;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Services\ComplaintVisibilityService;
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
        ->and($c->number)->toMatch('/^CMP-2026-\d{4}$/')
        ->and($c->routing_department_id)->toBe($this->w->it->id)
        ->and(handlerIds($c))->toBe([$this->w->itManager->id])
        ->and($c->due_at?->toDateString())->toBe('2026-12-03'); // 10 working days (Fridays off): Mon 23 … Thu 3
});

it('forces confidential for a manager with rights over the complainant (direct or up the chain)', function (string $accused) {
    $c = CoreWorld::file($this->w->employee, [$this->w->{$accused}]);

    expect($c->level)->toBe(ComplaintLevel::Confidential)
        ->and($c->channel)->toBe(ComplaintChannel::Administration)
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
    'administration role (also the director)' => ['admin', ForcedLevelReason::AdministrationHrStaff],
    'member of an Admin/HR department' => ['hrStaff', ForcedLevelReason::AdministrationHrStaff],
    'deputy CEO' => ['deputy', ForcedLevelReason::DeputyCeo],
]);

it('sends a complaint against the CEO to the owner channel', function () {
    $c = CoreWorld::file($this->w->employee, [$this->w->ceo]);

    expect($c->level)->toBe(ComplaintLevel::Owner)
        ->and($c->channel)->toBe(ComplaintChannel::Owner)
        ->and(handlerIds($c))->toBe([$this->w->owner->id]);
});

it('sends the CEO\'s own complaint against Admin/HR to the owner channel', function () {
    expect(CoreWorld::file($this->w->ceo, [$this->w->hr])->level)->toBe(ComplaintLevel::Owner);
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
        'owner' => [CoreWorld::user($w->ops, ['owner'])],
        'six' => [$w->colleague, $w->gmManager, $w->opsWorker, $w->hrStaff, $w->deputy, $w->hr],
        'duplicate' => [$w->colleague, $w->colleague],
    };

    expect(fn () => CoreWorld::file($w->employee, $accused))->toThrow(ValidationException::class, __($key, ['max' => 5]));
})->with([
    'self' => ['self', 'complaints.cannot_accuse_self'],
    'the owner' => ['owner', 'complaints.cannot_accuse_owner'],
    'more than 5' => ['six', 'complaints.accused_count'],
    'duplicate' => ['duplicate', 'complaints.accused_duplicate'],
]);

it('sends a manager\'s own normal complaint to Administration', function () {
    $c = CoreWorld::file($this->w->itManager, [$this->w->employee]);

    expect($c->channel)->toBe(ComplaintChannel::Administration)
        ->and(handlerIds($c))->toEqualCanonicalizing([$this->w->hr->id, $this->w->admin->id]);
});

it('walks up the tree when the department has no usable manager, and goes to Administration at the top', function () {
    $this->w->it->update(['manager_employee_id' => null]);
    expect(handlerIds(CoreWorld::file($this->w->employee, [$this->w->colleague])))->toBe([$this->w->gmManager->id]);

    $c = CoreWorld::file($this->w->opsWorker, [$this->w->deputy], ComplaintLevel::Normal);
    expect($c->channel)->toBe(ComplaintChannel::Ceo); // deputy forces VC

    $c = CoreWorld::file($this->w->opsWorker, [CoreWorld::user($this->w->ops)]);
    expect($c->channel)->toBe(ComplaintChannel::Administration); // OPS has no manager at all
});

it('routes a very confidential complaint with no possible CEO handler to the owner channel', function () {
    $this->w->ceo->update(['is_active' => false]);

    expect(CoreWorld::file($this->w->employee, [$this->w->hr])->channel)->toBe(ComplaintChannel::Owner);
});

it('refuses to file when not even the owner channel has a handler', function () {
    $this->w->owner->update(['is_active' => false]);

    expect(fn () => CoreWorld::file($this->w->employee, [$this->w->ceo]))->toThrow(ValidationException::class, __('complaints.no_handler'));
    expect(Complaint::query()->count())->toBe(0);
});

it('numbers complaints without gaps per year', function () {
    $a = CoreWorld::file($this->w->employee, [$this->w->colleague]);
    $b = CoreWorld::file($this->w->colleague, [$this->w->employee]);

    expect((int) substr($b->number, -4))->toBe((int) substr($a->number, -4) + 1);
});

describe('an accused department is never lower than naming its current manager (owner decision)', function () {
    it('sends a complaint against the Executive office (run by the CEO) to the owner channel', function () {
        $executive = Department::factory()->create(['code' => 'EXEC', 'manager_employee_id' => $this->w->ceo->employee_id]);

        $c = CoreWorld::file($this->w->employee, [$executive]);

        expect($c->level)->toBe(ComplaintLevel::Owner)
            ->and($c->channel)->toBe(ComplaintChannel::Owner)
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
