<?php

namespace Database\Seeders;

use Database\Seeders\Concerns\RefusesProduction;
use Illuminate\Database\Seeder;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Organization\Models\JobTitle;

/**
 * Known, test-ready login accounts for LOCAL development (never runs in production). Idempotent: safe to run
 * repeatedly, it creates what is missing and resets the known password, `is_active` and `must_change_password`.
 *
 * Every account uses the password "password1". Sign in with the email or the employee number.
 */
class DemoAccountsSeeder extends Seeder
{
    use RefusesProduction;

    public const string PASSWORD = 'password1';

    /**
     * email => [employee number, department code, extra roles, heads that department]
     * The `employee` role is always added; the system admin has no employee record (see below).
     *
     * @var array<string, array{0: string, 1: string, 2: list<Role>, 3: bool}>
     */
    private const array ACCOUNTS = [
        'hr.manager@demo.test' => ['E2001', 'ADM', [Role::Hr], false],
        'hr@demo.test' => ['E2002', 'ADM', [Role::Hr], false],
        'ceo@demo.test' => ['E3001', 'ADM', [Role::Ceo], false],
        // The Deputy CEO heads the HR department (owner, 2026-11-23): HR staff leave routes to the Deputy.
        'deputy.ceo@demo.test' => ['E3002', 'ADM', [Role::DeputyCeo], true],
        'it.manager@demo.test' => ['E4001', 'IT', [], true],
        'support.manager@demo.test' => ['E4002', 'IT-SUP', [], true],
        'storekeeper@demo.test' => ['E5001', 'ADM', [Role::Storekeeper], false],
        'employee1@demo.test' => ['E1001', 'IT-SUP', [], false],
        'employee2@demo.test' => ['E1002', 'IT', [], false],
        'employee3@demo.test' => ['E1003', 'IT-SUP', [], false],
        'employee4@demo.test' => ['E1004', 'IT', [], false],
        'employee5@demo.test' => ['E1005', 'IT-SUP', [], false],
        'employee6@demo.test' => ['E1006', 'IT', [], false],
    ];

    public function run(): void
    {
        if (app()->environment('production')) {
            $this->command?->error('DemoAccountsSeeder never runs in production.');

            return;
        }

        $departments = [
            'ADM' => $this->department('ADM', 'الإدارة والموارد البشرية', 'Administration & HR'),
            'IT' => $this->department('IT', 'تقنية المعلومات', 'Information Technology'),
        ];
        $departments['IT-SUP'] = $this->department('IT-SUP', 'الدعم الفني', 'IT Support', $departments['IT']);

        foreach (self::ACCOUNTS as $email => [$number, $code, $roles, $heads]) {
            $user = User::query()->whereRaw('lower(email) = ?', [$email])->first();
            $employee = $user->employee
                ?? Employee::query()->where('employee_number', $number)->first()
                ?? Employee::factory()->inDepartment($departments[$code])->create([
                    'email' => $email,
                    'job_title_id' => (JobTitle::query()->first() ?? JobTitle::factory()->create())->id,
                ]);

            $employee->forceFill(['employee_number' => $number])->save();
            $user ??= User::factory()->forEmployee($employee)->create();
            $user->forceFill([
                'employee_id' => $employee->id,
                'password' => self::PASSWORD,
                'is_active' => true,
                'must_change_password' => false,
            ])->save();
            $user->syncRoles([Role::Employee->value, ...array_map(fn (Role $role): string => $role->value, $roles)]);

            if ($heads) {
                $departments[$code]->forceFill(['manager_employee_id' => $employee->id])->save();
            }
        }

        // The system admin has no employee record (and so no employee number): sign in with the email.
        $admin = User::query()->whereRaw('lower(email) = ?', ['sysadmin@demo.test'])->first()
            ?? User::factory()->create(['name' => 'Demo System Admin', 'email' => 'sysadmin@demo.test']);
        $admin->forceFill(['password' => self::PASSWORD, 'is_active' => true, 'must_change_password' => false])->save();
        $admin->syncRoles([Role::SystemAdmin->value]);
    }

    private function department(string $code, string $ar, string $en, ?Department $parent = null): Department
    {
        return Department::query()->where('code', $code)->first()
            ?? ($parent ? Department::factory()->childOf($parent) : Department::factory())
                ->create(['code' => $code, 'name_ar' => $ar, 'name_en' => $en]);
    }
}
