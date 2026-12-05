<?php

declare(strict_types=1);

use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Enums\EmploymentType;
use Modules\Employees\Enums\Gender;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Leave\Enums\DayPart;
use Modules\Leave\Enums\LeaveRequestStatus;
use Modules\Leave\Models\EmployeeLeaveEntitlement;
use Modules\Leave\Models\LeaveRequest;
use Modules\Organization\Models\Department;

require_once __DIR__.'/Support/helpers.php';

// Today is Thursday 19 November 2026; Friday is the weekend.
beforeEach(function () {
    lvSetup();
    $this->travelTo('2026-11-19 10:00:00');
    $this->department = Department::factory()->create();
    $this->employee = lvEmployee(['department_id' => $this->department->id, 'gender' => Gender::Male]);
    $this->user = userWithRoles(employee: $this->employee);
});

function lvQuote(array $payload, string $code = 'annual', array $headers = []): TestResponse
{
    return test()->postJson('/api/v1/leave-requests/quote', ['leave_type_id' => lvType($code)->id, ...$payload], $headers);
}

it('counts the days and returns the balance before and after, writing nothing', function () {
    Sanctum::actingAs($this->user);

    lvQuote(['starts_on' => '2026-11-22', 'ends_on' => '2026-11-24'])
        ->assertOk()
        ->assertJsonPath('data.employee_id', $this->employee->id)
        ->assertJsonPath('data.amount', 3)
        ->assertJsonPath('data.unit', 'days')
        ->assertJsonCount(3, 'data.days')
        ->assertJsonPath('data.balances.0', ['year' => 2026, 'month' => null, 'date' => '2026-11-22', 'before' => 19.25, 'after' => 16.25, 'sufficient' => true])
        ->assertJsonPath('data.sufficient', true)
        ->assertJsonPath('data.attachment_required', false);

    expect(LeaveRequest::query()->count())->toBe(0);
});

it('reports an insufficient balance with 200 and sufficient = false (pending leave reserves, R13)', function () {
    lvRequest($this->employee, lvType('annual'), array_map(fn (int $d) => sprintf('2026-10-%02d', $d), [4, 5, 6, 7, 8, 11, 12, 13, 14, 15, 18, 19, 20, 21, 22, 25, 26, 27]), LeaveRequestStatus::Pending);
    Sanctum::actingAs($this->user);

    lvQuote(['starts_on' => '2026-11-22', 'ends_on' => '2026-11-24'])
        ->assertOk()
        ->assertJsonPath('data.balances.0.before', 1.25)
        ->assertJsonPath('data.balances.0.after', -1.75)
        ->assertJsonPath('data.sufficient', false);
});

it('checks each calendar year at its own first day, with only that year\'s accrual (R14, E10)', function () {
    Sanctum::actingAs($this->user);

    lvQuote(['starts_on' => '2026-12-30', 'ends_on' => '2027-01-03']) // Wed, Thu | Fri (weekend), Sat, Sun
        ->assertOk()
        ->assertJsonPath('data.amount', 4)
        ->assertJsonPath('data.balances.0', ['year' => 2026, 'month' => null, 'date' => '2026-12-30', 'before' => 21, 'after' => 19, 'sufficient' => true])
        ->assertJsonPath('data.balances.1', ['year' => 2027, 'month' => null, 'date' => '2027-01-02', 'before' => 1.75, 'after' => -0.25, 'sufficient' => false])
        ->assertJsonPath('data.sufficient', false);
});

it('no longer offers half days (owner decision): only full days', function () {
    Sanctum::actingAs($this->user);

    lvQuote(['starts_on' => '2026-11-24', 'day_part' => 'first_half'])->assertUnprocessable()->assertJsonValidationErrors('day_part');
    lvQuote(['starts_on' => '2026-11-24', 'day_part' => 'full'])
        ->assertOk()->assertJsonPath('data.amount', 1)->assertJsonPath('data.day_part', 'full')->assertJsonPath('data.days.0.part', 'full');
});

it('applies the notice rule (D7), skipped for leave.record_any_date', function () {
    Sanctum::actingAs($this->user);
    lvQuote(['starts_on' => '2026-11-19'])->assertUnprocessable()->assertJsonValidationErrors('starts_on');
    lvQuote(['starts_on' => '2026-11-21'])->assertOk(); // Saturday = next working day

    Sanctum::actingAs(userWithRoles([Role::Hr]));
    lvQuote(['employee_id' => $this->employee->id, 'starts_on' => '2026-11-10'])->assertOk();
});

it('refuses a type the employee is not eligible for (I2) or of the wrong gender', function () {
    $trainee = lvEmployee(type: EmploymentType::trainee());
    Sanctum::actingAs(userWithRoles(employee: $trainee));

    lvQuote(['starts_on' => '2026-11-22'], 'annual', ['Accept-Language' => 'en'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['leave_type_id' => 'Annual leave is not available for trainees.']);

    Sanctum::actingAs($this->user);
    lvQuote(['starts_on' => '2026-11-25'], 'maternity')->assertUnprocessable()->assertJsonValidationErrors('leave_type_id');
});

it('computes the 98 calendar days of maternity leave and requires the document (no balance)', function () {
    $woman = lvEmployee(['gender' => Gender::Female]);
    Sanctum::actingAs(userWithRoles(employee: $woman));

    lvQuote(['starts_on' => '2026-11-25'], 'maternity')
        ->assertOk()
        ->assertJsonPath('data.ends_on', '2027-03-02')
        ->assertJsonPath('data.amount', 98)
        ->assertJsonPath('data.balances', null)
        ->assertJsonPath('data.sufficient', true)
        ->assertJsonPath('data.attachment_required', true);

    lvQuote(['starts_on' => '2026-11-25', 'ends_on' => '2026-12-31'], 'maternity')->assertUnprocessable()->assertJsonValidationErrors('ends_on');
    lvQuote(['starts_on' => '2026-11-19'], 'maternity')->assertUnprocessable()->assertJsonValidationErrors('starts_on');
});

it('quotes hourly leave against the month\'s quota, same day only, 30–180 minutes', function () {
    lvRequest($this->employee, lvType('hourly'), ['2026-11-10'], part: DayPart::Hours, amountPerDay: 60, startsAt: '09:00', endsAt: '10:00');
    Sanctum::actingAs($this->user);

    lvQuote(['starts_on' => '2026-11-19', 'starts_at' => '13:00', 'ends_at' => '14:30'], 'hourly')
        ->assertOk()
        ->assertJsonPath('data.unit', 'minutes')
        ->assertJsonPath('data.amount', 90)
        ->assertJsonPath('data.starts_at', '13:00')
        ->assertJsonPath('data.balances.0', ['year' => 2026, 'month' => 11, 'date' => '2026-11-19', 'before' => 120, 'after' => 30, 'sufficient' => true]);

    lvQuote(['starts_on' => '2026-11-19', 'starts_at' => '13:00', 'ends_at' => '13:15'], 'hourly')->assertUnprocessable()->assertJsonValidationErrors('ends_at');
    lvQuote(['starts_on' => '2026-11-19', 'starts_at' => '08:00', 'ends_at' => '11:15'], 'hourly')->assertUnprocessable()->assertJsonValidationErrors('ends_at');
    lvQuote(['starts_on' => '2026-11-21', 'starts_at' => '09:00', 'ends_at' => '10:00'], 'hourly')->assertUnprocessable()->assertJsonValidationErrors('starts_on');
});

it('applies the sick late-submission window and the attachment rule', function () {
    Sanctum::actingAs($this->user);

    lvQuote(['starts_on' => '2026-11-10', 'ends_on' => '2026-11-12'], 'sick')->assertUnprocessable()->assertJsonValidationErrors('ends_on');
    lvQuote(['starts_on' => '2026-11-17', 'ends_on' => '2026-11-18'], 'sick')
        ->assertOk()->assertJsonPath('data.amount', 2)->assertJsonPath('data.attachment_required', true);
    lvQuote(['starts_on' => '2026-11-18'], 'sick')->assertOk()->assertJsonPath('data.attachment_required', false);
});

it('limits unpaid leave to 30 working days and requires a start after today', function () {
    Sanctum::actingAs($this->user);

    lvQuote(['starts_on' => '2026-11-21', 'ends_on' => '2027-01-03'], 'unpaid')->assertUnprocessable()->assertJsonValidationErrors('ends_on');
    lvQuote(['starts_on' => '2026-11-21', 'ends_on' => '2026-11-26'], 'unpaid')->assertOk()->assertJsonPath('data.balances', null);
});

it('refuses overlaps with active leave', function () {
    lvRequest($this->employee, lvType('annual'), ['2026-11-24']);
    lvRequest($this->employee, lvType('sick'), ['2026-11-29'], LeaveRequestStatus::Rejected)->days()->update(['is_active' => false]);
    Sanctum::actingAs($this->user);

    lvQuote(['starts_on' => '2026-11-22', 'ends_on' => '2026-11-24'])->assertUnprocessable()->assertJsonValidationErrors('starts_on');
    lvQuote(['starts_on' => '2026-11-24'])->assertUnprocessable()->assertJsonValidationErrors('starts_on');
    lvQuote(['starts_on' => '2026-11-29'])->assertOk(); // the rejected leave no longer counts
});

it('refuses hourly leave on a day with day leave and overlapping hourly leave', function () {
    lvRequest($this->employee, lvType('annual'), ['2026-11-19']);
    Sanctum::actingAs($this->user);

    lvQuote(['starts_on' => '2026-11-19', 'starts_at' => '09:00', 'ends_at' => '10:00'], 'hourly')->assertUnprocessable()->assertJsonValidationErrors('starts_on');

    $other = lvEmployee();
    lvRequest($other, lvType('hourly'), ['2026-11-19'], LeaveRequestStatus::Pending, DayPart::Hours, 60, '09:00:00', '10:00:00');
    Sanctum::actingAs(userWithRoles(employee: $other));

    lvQuote(['starts_on' => '2026-11-19', 'starts_at' => '09:30', 'ends_at' => '10:30'], 'hourly')->assertUnprocessable()->assertJsonValidationErrors('starts_on');
    lvQuote(['starts_on' => '2026-11-19', 'starts_at' => '10:00', 'ends_at' => '11:00'], 'hourly')->assertOk();
});

it('lets a department manager quote on behalf of their staff, not of others (D4)', function () {
    $manager = Employee::factory()->create();
    makeDepartmentManager($manager, $this->department);
    Sanctum::actingAs(userWithRoles(employee: $manager));

    lvQuote(['employee_id' => $this->employee->id, 'starts_on' => '2026-11-22'])->assertOk();
    lvQuote(['employee_id' => lvEmployee()->id, 'starts_on' => '2026-11-22'])->assertForbidden();

    Sanctum::actingAs(userWithRoles([Role::DeputyCeo]));
    lvQuote(['employee_id' => $this->employee->id, 'starts_on' => '2026-11-22'])->assertForbidden();
});

it('validates the payload', function () {
    Sanctum::actingAs($this->user);

    $this->postJson('/api/v1/leave-requests/quote', [])->assertUnprocessable()->assertJsonValidationErrors(['leave_type_id', 'starts_on']);
    lvQuote(['starts_on' => '22-11-2026', 'day_part' => 'second_half', 'starts_at' => '9am', 'employee_id' => 'nope'])
        ->assertUnprocessable()->assertJsonValidationErrors(['starts_on', 'day_part', 'starts_at', 'employee_id']);
    lvQuote(['employee_id' => '01890000-0000-7000-8000-000000000000', 'starts_on' => '2026-11-22'])
        ->assertUnprocessable()->assertJsonValidationErrors('employee_id');
});

it('refuses an inactive type, a terminated employee, and dates before the hire date', function () {
    $newHire = lvEmployee(hire: '2026-12-01');
    Sanctum::actingAs(userWithRoles([Role::Hr]));

    lvQuote(['employee_id' => $newHire->id, 'starts_on' => '2026-11-22'])->assertUnprocessable()->assertJsonValidationErrors('starts_on');

    $gone = lvEmployee(['status' => 'terminated', 'terminated_at' => '2026-10-01', 'termination_reason' => 'x']);
    lvQuote(['employee_id' => $gone->id, 'starts_on' => '2026-11-22'])->assertUnprocessable()->assertJsonValidationErrors('employee_id');

    lvType('annual')->update(['is_active' => false]);
    lvQuote(['employee_id' => $this->employee->id, 'starts_on' => '2026-11-22'])->assertUnprocessable()->assertJsonValidationErrors('leave_type_id');
});

it('needs an employee record to quote for oneself, and authentication', function () {
    Sanctum::actingAs(userWithRoles([Role::SystemAdmin], withEmployee: false));
    lvQuote(['starts_on' => '2026-11-22'])->assertForbidden();

    $this->app['auth']->forgetGuards();
    $this->withoutToken()->postJson('/api/v1/leave-requests/quote', [])->assertUnauthorized();
});

it('uses the override amount in the quote', function () {
    EmployeeLeaveEntitlement::query()->create(['employee_id' => $this->employee->id, 'leave_type_id' => lvType('annual')->id, 'amount' => 12, 'effective_from' => '2020-01-01']);
    Sanctum::actingAs($this->user);

    lvQuote(['starts_on' => '2026-11-22'])->assertOk()->assertJsonPath('data.balances.0.before', 11);
});
