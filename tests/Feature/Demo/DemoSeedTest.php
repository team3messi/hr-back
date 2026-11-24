<?php

declare(strict_types=1);

/*
 * The LOCAL demo seed (owner request 2026-11-24): every known demo login is kept exactly (email, employee number,
 * department, roles, password1), the organization has 5 departments with a head and 3–6 employees each, HR has 3
 * members; the seeders refuse production.
 */

use Carbon\CarbonImmutable;
use Database\Seeders\DefaultScheduleSeeder;
use Database\Seeders\DemoOrganizationSeeder;
use Database\Seeders\DemoScenarioSeeder;
use Database\Seeders\HrContentSeeder;
use Database\Seeders\LeaveSetupSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Modules\Identity\Models\User;
use Modules\Leave\Models\LeaveType;
use Modules\Leave\Services\BalanceCalculator;
use Modules\Organization\Models\Department;

/** The logins that existed before the demo rework: email => [number, department, roles, heads]. */
const DEMO_KNOWN_LOGINS = [
    'admin@demo.test' => ['E58122', 'ADM', ['employee', 'hr'], ''],
    'ceo@demo.test' => ['E3001', 'ADM', ['ceo', 'employee'], ''],
    'deputy.ceo@demo.test' => ['E3002', 'ADM', ['deputy_ceo', 'employee'], ''],
    'employee1@demo.test' => ['E1001', 'IT-SUP', ['employee'], ''],
    'employee2@demo.test' => ['E1002', 'IT', ['employee'], ''],
    'employee3@demo.test' => ['E1003', 'IT-SUP', ['employee'], ''],
    'employee4@demo.test' => ['E1004', 'IT', ['employee'], ''],
    'employee5@demo.test' => ['E1005', 'IT-SUP', ['employee'], ''],
    'employee6@demo.test' => ['E1006', 'IT', ['employee'], ''],
    'hr@demo.test' => ['E2002', 'ADM', ['employee', 'hr'], ''],
    'hr.manager@demo.test' => ['E2001', 'ADM', ['employee', 'hr'], 'ADM'],
    'it.manager@demo.test' => ['E4001', 'IT', ['employee'], 'IT'],
    'storekeeper@demo.test' => ['E5001', 'ADM', ['employee', 'storekeeper'], ''],
    'support.manager@demo.test' => ['E4002', 'IT-SUP', ['employee'], 'IT-SUP'],
    'sysadmin@demo.test' => ['—', '—', ['system_admin'], ''],
];

function demoBase(): void
{
    test()->seed([RolesAndPermissionsSeeder::class, DefaultScheduleSeeder::class, LeaveSetupSeeder::class, HrContentSeeder::class]);
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
});

it('keeps every known demo login exactly (email, number, department, roles, head, password1)', function () {
    demoBase();
    $this->seed(DemoOrganizationSeeder::class);

    $rows = collect(DemoOrganizationSeeder::logins())->keyBy('email');
    foreach (DEMO_KNOWN_LOGINS as $email => [$number, $department, $roles, $heads]) {
        $row = $rows->get($email);
        expect($row)->not->toBeNull("{$email} is missing");
        $actualRoles = explode(', ', $row['roles']);
        sort($actualRoles);
        expect([$row['number'], $row['department'], $actualRoles, $row['heads']])->toBe([$number, $department, $roles, $heads], $email);
        $user = User::query()->whereRaw('lower(email) = ?', [$email])->firstOrFail();
        expect(Hash::check('password1', $user->password))->toBeTrue("{$email}: not password1")
            ->and($user->must_change_password)->toBeFalse()
            ->and($user->is_active)->toBeTrue();
    }
});

it('builds 5 departments, each with a head and 3–6 employees, and 3 HR members', function () {
    demoBase();
    $this->seed(DemoOrganizationSeeder::class);

    foreach (Department::query()->get() as $department) {
        $staff = DB::table('employees')->where('department_id', $department->id)->count();
        expect($department->manager_employee_id)->not->toBeNull("{$department->code} has no head")
            ->and($staff)->toBeGreaterThanOrEqual(4, "{$department->code}: {$staff}")->toBeLessThanOrEqual(7);
    }
    expect(Department::query()->count())->toBe(5)
        ->and(User::query()->role('hr')->count())->toBe(3)
        ->and(DB::table('contracts')->count())->toBe(DB::table('employees')->count(), 'an employee has no contract');
});

it('gives every employee an English full_name_en and makes every *.manager account head its own department (BE-06)', function () {
    demoBase();
    $this->seed(DemoOrganizationSeeder::class);

    foreach (DB::table('employees')->get(['employee_number', 'full_name_en', 'full_name_ar']) as $employee) {
        expect($employee->full_name_en)->toMatch('/^[A-Za-z][A-Za-z .\'-]+$/', "{$employee->employee_number}: full_name_en is not English")
            ->and($employee->full_name_en)->not->toBe($employee->full_name_ar);
    }

    $managers = User::query()->where('email', 'like', '%.manager@demo.test')->with('employee.department')->get();
    expect($managers)->toHaveCount(5);
    foreach ($managers as $manager) {
        $department = $manager->employee?->department;
        expect($department)->not->toBeNull("{$manager->email} has no department")
            ->and($department->manager_employee_id)->toBe($manager->employee->id, "{$manager->email} does not head {$department->code}");
    }
});

it('refuses to run in production, writing nothing', function () {
    demoBase();
    app()['env'] = 'production';
    $before = DB::table('users')->count();
    expect(fn () => app(DemoOrganizationSeeder::class)->setContainer(app())->__invoke())->toThrow(RuntimeException::class, 'never run in production');
    expect(DB::table('users')->count())->toBe($before);
});

it('hr:demo-reset refuses outside APP_ENV=local, and on a test database even in local; nothing is wiped', function () {
    Storage::fake('local');
    Storage::disk('local')->put('keep/me.txt', 'x');
    $users = DB::table('users')->count();

    $this->artisan('hr:demo-reset', ['--force' => true])->assertFailed()->expectsOutputToContain('APP_ENV=local');

    app()['env'] = 'local';
    $this->artisan('hr:demo-reset', ['--force' => true])->assertFailed()->expectsOutputToContain('test database');

    expect(Storage::disk('local')->exists('keep/me.txt'))->toBeTrue()
        ->and(DB::table('users')->count())->toBe($users);
});

it('fills every module with realistic data through the real actions', function () {
    Storage::fake('local');
    demoBase();
    $this->seed([DemoOrganizationSeeder::class, DemoScenarioSeeder::class]);

    $count = fn (string $table, array $where = []): int => DB::table($table)->where($where)->count();
    expect($count('leave_requests', ['status' => 'pending']))->toBeGreaterThan(0)
        ->and($count('leave_requests', ['status' => 'approved']))->toBeGreaterThan(0)
        ->and($count('leave_requests', ['status' => 'rejected']))->toBeGreaterThan(0)
        ->and($count('attendance_punches'))->toBeGreaterThan(300)
        ->and($count('fingerprint_corrections'))->toBe(2)
        ->and($count('administrative_needs'))->toBe(3)
        ->and($count('fault_reports'))->toBe(2)
        ->and($count('memos'))->toBe(2)
        ->and($count('store_items'))->toBeGreaterThanOrEqual(15)
        ->and($count('handovers'))->toBeGreaterThanOrEqual(6)
        ->and($count('custody_records'))->toBeGreaterThan(10)
        ->and($count('rooms'))->toBe(4)
        ->and($count('inventory_counts', ['status' => 'submitted']))->toBe(1)
        ->and($count('employee_evaluations'))->toBeGreaterThan(10)
        ->and($count('complaints'))->toBe(4)
        // V30: no complaint names the CEO; the CEO's own complaint against HR staff is the Deputy's alone.
        ->and($count('complaints', ['channel' => 'deputy_ceo', 'level' => 'ceo_accused']))->toBe(1)
        ->and(DB::table('complaint_parties')->where('employee_id', User::query()->whereRaw('lower(email) = ?', ['ceo@demo.test'])->value('employee_id'))->exists())->toBeFalse()
        ->and($count('thank_you_letters'))->toBe(1)
        ->and($count('warnings'))->toBe(1)
        ->and($count('contract_renewal_cases'))->toBeGreaterThanOrEqual(1)
        ->and($count('trainings'))->toBe(3)
        ->and($count('candidates'))->toBe(4)
        ->and($count('correspondence'))->toBe(4)
        ->and($count('clearances'))->toBe(1);
});

it('hr:demo-reset refuses a database with active accounts outside @demo.test (real data); disabled ones and the initial admin are fine', function () {
    Storage::fake('local');
    app()['env'] = 'local';
    $real = User::factory()->create(['email' => 'real.person@company.example']);

    $this->artisan('hr:demo-reset', ['--force' => true])->assertFailed()->expectsOutputToContain('outside @demo.test');

    $real->forceFill(['is_active' => false])->save();
    User::factory()->create(['email' => 'first.admin@company.example']);
    config(['hr.initial_admin.email' => 'First.Admin@company.example']);
    $this->artisan('hr:demo-reset', ['--force' => true])->assertFailed()->expectsOutputToContain('test database'); // the next guard
});

it('gives last year\'s leave through the real carry-over job: at most 10 days carried, no free opening balances (BE-07)', function () {
    Storage::fake('local');
    demoBase();
    $this->seed([DemoOrganizationSeeder::class, DemoScenarioSeeder::class]);

    $carry = DB::table('leave_balance_entries')->where('kind', 'carry_over');
    expect(DB::table('leave_balance_entries')->where('kind', 'opening')->count())->toBe(0)
        ->and((clone $carry)->count())->toBeGreaterThan(0)
        ->and((float) (clone $carry)->max('amount'))->toBeLessThanOrEqual(10.0);

    $employee = User::query()->whereRaw('lower(email) = ?', ['employee2@demo.test'])->firstOrFail()->employee;
    $annual = app(BalanceCalculator::class)->balance($employee, LeaveType::query()->where('code', 'annual')->firstOrFail(), CarbonImmutable::today());
    $sum = $annual->opening + $annual->accrued + $annual->granted + $annual->carriedOver - $annual->forfeited
        - $annual->movedToNextYear + $annual->adjustments - $annual->used - $annual->reserved;
    expect($annual->carriedOver)->toBeLessThanOrEqual(10.0)
        ->and($annual->reserved)->toBeGreaterThan(0.0) // employee2's pending family leave
        ->and(round($annual->available, 2))->toBe(round($sum, 2));
});
