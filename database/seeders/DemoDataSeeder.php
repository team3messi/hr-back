<?php

namespace Database\Seeders;

use Database\Seeders\Concerns\RefusesProduction;
use Illuminate\Database\Seeder;
use Modules\Documents\Models\DocumentType;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Organization\Models\JobTitle;

/**
 * FAKE data for local development only (never runs in production).
 * All demo accounts use the password "password1".
 */
class DemoDataSeeder extends Seeder
{
    use RefusesProduction;

    public function run(): void
    {
        $admin = Department::factory()->create(['code' => 'ADM', 'name_ar' => 'الإدارة والموارد البشرية', 'name_en' => 'Administration & HR']);
        $it = Department::factory()->create(['code' => 'IT', 'name_ar' => 'تقنية المعلومات', 'name_en' => 'Information Technology']);
        $support = Department::factory()->childOf($it)->create(['code' => 'IT-SUP', 'name_ar' => 'الدعم الفني', 'name_en' => 'IT Support']);

        $titles = JobTitle::factory()->count(5)->create();

        $make = function (Department $department, string $email, array $roles = []) use ($titles): Employee {
            $employee = Employee::factory()->inDepartment($department)->create([
                'email' => $email,
                'job_title_id' => $titles->random()->id,
            ]);
            $user = User::factory()->forEmployee($employee)->create();
            $user->assignRole([Role::Employee->value, ...$roles]);

            return $employee;
        };

        // Phase 9 (V1): Administration and HR are one role; the department head is the HR manager.
        $hrManager = $make($admin, 'hr.manager@demo.test', [Role::Hr->value]);
        $make($admin, 'hr@demo.test', [Role::Hr->value]);
        $make($admin, 'ceo@demo.test', [Role::Ceo->value]);
        $make($admin, 'deputy.ceo@demo.test', [Role::DeputyCeo->value]);
        $itManager = $make($it, 'it.manager@demo.test');
        $supportManager = $make($support, 'support.manager@demo.test');

        $admin->update(['manager_employee_id' => $hrManager->id]);
        $it->update(['manager_employee_id' => $itManager->id]);
        $support->update(['manager_employee_id' => $supportManager->id]);

        foreach (range(1, 6) as $i) {
            $make($i % 2 === 0 ? $it : $support, "employee{$i}@demo.test");
        }

        User::factory()->create(['name' => 'Demo System Admin', 'email' => 'sysadmin@demo.test'])
            ->assignRole(Role::SystemAdmin->value);

        DocumentType::factory()->create(['name_ar' => 'الهوية الوطنية', 'name_en' => 'National ID', 'has_expiry' => true]);
        DocumentType::factory()->visibleToManager()->create(['name_ar' => 'شهادة', 'name_en' => 'Certificate']);
        DocumentType::factory()->visibleToManager()->create(['name_ar' => 'السيرة الذاتية', 'name_en' => 'CV']);
    }
}
