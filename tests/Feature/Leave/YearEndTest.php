<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Database\Seeders\LeaveSetupSeeder;
use Modules\Employees\Enums\EmploymentType;
use Modules\Identity\Enums\Role;
use Modules\Leave\Actions\RunCarryOver;
use Modules\Leave\Enums\LedgerKind;
use Modules\Leave\Enums\PayoutStatus;
use Modules\Leave\Models\LeaveBalanceEntry;
use Modules\Leave\Models\LeaveEntitlementDefault;
use Modules\Leave\Models\LeaveYearEndChoice;
use Modules\Leave\Services\BalanceCalculator;

require_once __DIR__.'/Support/helpers.php';

/*
 * V53: annual leave accrues 2 days a month (24 a year) and, at year end, the employee chooses to carry the
 * remaining days over or take them as a payout (HR approves); no choice means a payout.
 */

beforeEach(function () {
    lvSetup();
    // lvSetup keeps the old rate for the calculation tests; V53's seeded rate is restored here.
    LeaveEntitlementDefault::query()->where('leave_type_id', lvType('annual')->id)->where('amount', 21)->update(['amount' => 24]);
});

function yeEntries(string $employeeId, LedgerKind $kind): array
{
    return LeaveBalanceEntry::query()->where('employee_id', $employeeId)->where('kind', $kind)->orderBy('created_at')->pluck('amount')->all();
}

it('seeds annual leave at 24 days a year: exactly 2 a month', function () {
    $this->seed(LeaveSetupSeeder::class);
    $this->travelTo('2026-03-01 00:10:00');
    $employee = lvEmployee();

    $this->artisan('leave:accrue-monthly')->assertSuccessful();

    $accruals = LeaveBalanceEntry::query()->where('employee_id', $employee->id)->where('kind', LedgerKind::Accrual)->where('year', 2026)->pluck('amount')->all();
    expect($accruals)->toBe([2.0, 2.0, 2.0])
        ->and(lvAvailable($employee, 'annual', '2026-12-31'))->toBe(24.0);
});

describe('choosing (the employee, in December)', function () {
    it('lets the employee choose in December and change their mind, and lists it', function () {
        $team = lvTeam();
        $type = lvType('annual');
        $this->travelTo('2026-12-05 10:00:00');

        $this->actingAs($team['user'])->putJson("/api/v1/employees/{$team['employee']->id}/leave-year-end/{$type->id}", ['choice' => 'payout'])
            ->assertOk()->assertJsonPath('data.choice', 'payout')->assertJsonPath('data.status', null);
        $this->putJson("/api/v1/employees/{$team['employee']->id}/leave-year-end/{$type->id}", ['choice' => 'carry_over'])
            ->assertOk()->assertJsonPath('data.choice', 'carry_over');

        expect(LeaveYearEndChoice::query()->count())->toBe(1);

        $this->getJson("/api/v1/employees/{$team['employee']->id}/leave-year-end")
            ->assertOk()
            ->assertJsonPath('data.0.year', 2026)
            ->assertJsonPath('data.0.choice.choice', 'carry_over')
            ->assertJsonPath('data.0.can_choose', true)
            ->assertJsonPath('data.0.remaining', 24);
    });

    it('refuses outside December, and for anyone but the employee', function () {
        $team = lvTeam();
        $type = lvType('annual');
        $url = "/api/v1/employees/{$team['employee']->id}/leave-year-end/{$type->id}";

        $this->travelTo('2026-11-30 10:00:00');
        $this->actingAs($team['user'])->putJson($url, ['choice' => 'payout'])->assertUnprocessable()->assertJsonValidationErrors('choice');

        $this->travelTo('2026-12-02 10:00:00');
        $this->actingAs($team['hr'])->putJson($url, ['choice' => 'payout'])->assertForbidden();
        $this->actingAs($team['managerUser'])->putJson($url, ['choice' => 'payout'])->assertForbidden();
        $this->actingAs($team['managerUser'])->getJson("/api/v1/employees/{$team['employee']->id}/leave-year-end")
            ->assertOk()->assertJsonPath('data.0.can_choose', false);
    });
});

describe('closing the year', function () {
    it('carries everything over when the employee chose to', function () {
        $employee = lvEmployee();
        lvChooseCarryOver($employee, 2025);
        $this->travelTo('2026-01-01 00:30:00');

        app(RunCarryOver::class)->handle(2025);

        expect(yeEntries($employee->id, LedgerKind::CarryOver))->toBe([24.0])
            ->and(yeEntries($employee->id, LedgerKind::Payout))->toBe([])
            ->and(LeaveYearEndChoice::query()->sole()->status)->toBeNull();
    });

    it('makes a payout waiting for HR when nobody chose, closing the year at 0 with nothing carried', function () {
        $employee = lvEmployee();
        $this->travelTo('2026-01-01 00:30:00');

        app(RunCarryOver::class)->handle(2025);
        app(RunCarryOver::class)->handle(2025); // re-run: nothing new

        $payout = LeaveYearEndChoice::query()->sole();
        expect($payout->choice->value)->toBe('payout')
            ->and($payout->chosen_by_user_id)->toBeNull()
            ->and($payout->status)->toBe(PayoutStatus::Pending)
            ->and($payout->days)->toBe(24.0)
            ->and(yeEntries($employee->id, LedgerKind::Payout))->toBe([-24.0])
            ->and(yeEntries($employee->id, LedgerKind::CarryOver))->toBe([])
            ->and(lvAvailable($employee, 'annual', '2025-12-31'))->toBe(0.0);
    });
});

describe('HR decides payouts', function () {
    it('lists payouts, approves one (the days stay paid out) and rejects another (carried over instead)', function () {
        $paid = lvEmployee();
        $carried = lvEmployee();
        $hr = userWithRoles([Role::Hr]);
        $this->travelTo('2026-01-01 00:30:00');
        app(RunCarryOver::class)->handle(2025);
        $this->travelTo('2026-01-05 10:00:00');

        $this->actingAs($hr)->getJson('/api/v1/leave-payouts?status=pending')
            ->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('data.0.chosen_by_employee', false); // the HR account's own employee too

        $first = LeaveYearEndChoice::query()->where('employee_id', $paid->id)->sole();
        $second = LeaveYearEndChoice::query()->where('employee_id', $carried->id)->sole();

        $this->postJson("/api/v1/leave-payouts/{$first->id}/approve")->assertOk()->assertJsonPath('data.status', 'approved');
        $this->postJson("/api/v1/leave-payouts/{$second->id}/reject", [])->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->postJson("/api/v1/leave-payouts/{$second->id}/reject", ['note' => 'نرحّلها'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->postJson("/api/v1/leave-payouts/{$first->id}/approve")->assertUnprocessable();

        expect(yeEntries($paid->id, LedgerKind::Payout))->toBe([-24.0])
            ->and(yeEntries($paid->id, LedgerKind::CarryOver))->toBe([])
            ->and(yeEntries($carried->id, LedgerKind::Payout))->toBe([-24.0, 24.0])
            ->and(yeEntries($carried->id, LedgerKind::CarryOver))->toBe([24.0])
            ->and(lvAvailable($carried, 'annual', '2026-01-05'))->toBe(26.0) // 24 carried + January's 2
            ->and(lvAvailable($paid, 'annual', '2026-01-05'))->toBe(2.0);

        // A later re-run keeps both decisions.
        app(RunCarryOver::class)->handle(2025);
        expect(yeEntries($paid->id, LedgerKind::Payout))->toBe([-24.0])
            ->and(yeEntries($carried->id, LedgerKind::CarryOver))->toBe([24.0]);
    });

    it('never lets HR decide their own payout, and hides the list from employees', function () {
        $employee = lvEmployee();
        $self = userWithRoles([Role::Hr], employee: $employee);
        $plain = userWithRoles(employee: lvEmployee());
        $this->travelTo('2026-01-01 00:30:00');
        app(RunCarryOver::class)->handle(2025);
        $own = LeaveYearEndChoice::query()->where('employee_id', $employee->id)->sole();

        $this->actingAs($self)->postJson("/api/v1/leave-payouts/{$own->id}/approve")
            ->assertForbidden()->assertJsonPath('code', 'own_record');
        $this->actingAs($plain)->getJson('/api/v1/leave-payouts')->assertForbidden();

        expect($own->refresh()->status)->toBe(PayoutStatus::Pending);
    });
});

it('shows the payout in the balance breakdown of the closed year', function () {
    $employee = lvEmployee();
    $this->travelTo('2026-01-01 00:30:00');
    app(RunCarryOver::class)->handle(2025);

    $b = app(BalanceCalculator::class)->balance($employee, lvType('annual'), CarbonImmutable::parse('2025-12-31'));

    expect($b->paidOut)->toBe(24.0)->and($b->available)->toBe(0.0);
});

describe('notifications', function () {
    it('tells the employee when HR approves or rejects their payout, with the note', function () {
        $team = lvTeam();
        $this->travelTo('2026-01-01 00:30:00');
        app(RunCarryOver::class)->handle(2025);
        $payout = LeaveYearEndChoice::query()->where('employee_id', $team['employee']->id)->sole();

        $this->travelTo('2026-01-05 10:00:00');
        $this->actingAs($team['hr'])->postJson("/api/v1/leave-payouts/{$payout->id}/reject", ['note' => 'نرحّلها'])->assertOk();

        $data = $team['user']->notifications()->sole()->data;
        expect($data['kind'])->toBe('leave_payout_rejected')
            ->and($data['body'])->toContain('نرحّلها')->toContain('24')
            ->and($data['url_path'])->toBe('/me/profile?tab=leave');
    });

    it('reminds eligible employees on 1 December, and only those who have not chosen on the 24th', function () {
        $team = lvTeam();
        $trainee = userWithRoles(employee: lvEmployee(type: EmploymentType::trainee()));

        $this->travelTo('2026-11-30 09:00:00');
        $this->artisan('leave:year-end-reminder')->assertFailed();

        $this->travelTo('2026-12-01 09:00:00');
        $this->artisan('leave:year-end-reminder')->assertSuccessful();
        expect($team['user']->notifications()->sole()->data['kind'])->toBe('leave_year_end_due')
            ->and($team['managerUser']->notifications()->count())->toBe(1)
            ->and($trainee->notifications()->count())->toBe(0);

        lvChooseCarryOver($team['employee'], 2026);
        $this->travelTo('2026-12-24 09:00:00');
        $this->artisan('leave:year-end-reminder --final')->assertSuccessful();

        expect($team['user']->notifications()->count())->toBe(1)
            ->and($team['managerUser']->notifications()->latest()->first()?->data['kind'])->toBe('leave_year_end_last_call');
    });
});
