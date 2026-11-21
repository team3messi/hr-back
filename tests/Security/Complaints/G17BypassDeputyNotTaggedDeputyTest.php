<?php

declare(strict_types=1);

/*
 * BYPASS PROBE G-17 (owner decision (a)) (slave1 re-verify). Asserts the SAFE behaviour; FAILS while the bypass works.
 * Fix: PreviewComplaintLevel::resolve() refuses when the forced REASONS contain both Ceo and DeputyCeo
 * (src/Modules/Complaints/Actions/PreviewComplaintLevel.php:~77-82). But the reason is the FIRST matching rule:
 *  - LevelResolver::forParty() checks isAdminHrStaff() BEFORE the Deputy role (src/Modules/Complaints/Services/LevelResolver.php:~54-60),
 *    so a Deputy whose record sits in an is_admin_hr department is tagged administration_hr_staff;
 *  - a department run by the Deputy that is itself Admin & HR keeps its own reason (LevelResolver.php:97, "not above").
 * With the Deputy seat vacant (holder disabled) the router accepts it (ComplaintRouter.php seatIsVacant) and it waits
 * forever for a Deputy who is a party — exactly the G-17 failure. Safe: refused (ValidationException), nothing stored.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Complaints\Models\Complaint;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
});

it('G-17 bypass: naming the CEO and a Deputy who sits in Admin & HR is refused even when the seat is vacant', function () {
    $this->w->deputy->employee?->update(['department_id' => $this->w->hrd->id]);
    $this->w->deputy->update(['is_active' => false]);

    expect(fn () => CoreWorld::file($this->w->employee, [$this->w->ceo, $this->w->deputy]))
        ->toThrow(ValidationException::class);
    expect(Complaint::query()->count())->toBe(0);
});

it('G-17 bypass: naming the CEO and the Admin & HR department the Deputy runs is refused even when the seat is vacant', function () {
    $this->w->hrd->update(['manager_employee_id' => $this->w->deputy->employee_id]);
    $this->w->deputy->update(['is_active' => false]);

    expect(fn () => CoreWorld::file($this->w->employee, [$this->w->ceo, $this->w->hrd]))
        ->toThrow(ValidationException::class);
    expect(Complaint::query()->count())->toBe(0);
});
