<?php

declare(strict_types=1);

namespace Tests\Feature\Complaints\Core\Support;

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Artisan;
use LogicException;
use Modules\Complaints\Actions\FileComplaint;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\ComplaintPartyType;
use Modules\Complaints\Models\Complaint;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Shared\Services\Settings;

/**
 * Complaints core fixture:
 *
 *   GM (top, manager: $gmManager; the CEO works here too)
 *   └── IT (manager: $itManager): $employee, $colleague
 *   HRD (top, is_admin_hr): $hr (hr role, also HRD manager), $hrStaff (no role, member of HRD)
 *   OPS (top, no manager): $admin (administration role), $deputy (deputy_ceo), $opsWorker
 *   $ceo (ceo role, employee in GM), $owner, $auditor, $sysadmin (no employee records)
 *   $director = $admin (complaints_escalation_user_id)
 */
final class CoreWorld
{
    public Department $gm;

    public Department $it;

    public Department $hrd;

    public Department $ops;

    public User $gmManager;

    public User $itManager;

    public User $employee;

    public User $colleague;

    public User $hr;

    public User $hrStaff;

    public User $admin;

    public User $deputy;

    public User $opsWorker;

    public User $ceo;

    public User $owner;

    public User $auditor;

    public User $sysadmin;

    public static function build(): self
    {
        Artisan::call('db:seed', ['--class' => RolesAndPermissionsSeeder::class, '--force' => true]);

        $w = new self;
        $w->gm = Department::factory()->create(['code' => 'GM']);
        $w->it = Department::factory()->childOf($w->gm)->create(['code' => 'IT']);
        $w->hrd = Department::factory()->create(['code' => 'HRD']);
        $w->hrd->forceFill(['is_admin_hr' => true])->save();
        $w->ops = Department::factory()->create(['code' => 'OPS']);

        $w->gmManager = self::user($w->gm);
        $w->itManager = self::user($w->it);
        $w->employee = self::user($w->it);
        $w->colleague = self::user($w->it);
        $w->hr = self::user($w->hrd, ['hr']);
        $w->hrStaff = self::user($w->hrd);
        $w->admin = self::user($w->ops, ['administration']);
        $w->deputy = self::user($w->ops, ['deputy_ceo']);
        $w->opsWorker = self::user($w->ops);
        $w->ceo = self::user($w->gm, ['ceo']);

        $w->gm->update(['manager_employee_id' => $w->gmManager->employee_id]);
        $w->it->update(['manager_employee_id' => $w->itManager->employee_id]);
        $w->hrd->update(['manager_employee_id' => $w->hr->employee_id]);

        $w->owner = tap(User::factory()->create(['name' => 'Owner']))->assignRole('owner');
        $w->auditor = tap(User::factory()->create(['name' => 'Auditor']))->assignRole('auditor');
        $w->sysadmin = tap(User::factory()->create(['name' => 'Sysadmin']))->assignRole('system_admin');

        app(Settings::class)->set('complaints_escalation_user_id', $w->admin->id);

        return $w;
    }

    /** An active employee with an active account (roles: employee + $roles). */
    public static function user(Department $department, array $roles = []): User
    {
        $employee = Employee::factory()->inDepartment($department)->create();

        return tap(User::factory()->forEmployee($employee)->create())->assignRole(['employee', ...$roles])->refresh();
    }

    public static function employeeOf(User $user): Employee
    {
        return $user->employee ?? throw new LogicException('User without an employee record.');
    }

    /** @param  list<User|Department>  $accused */
    public static function file(User $complainant, array $accused, ComplaintLevel $level = ComplaintLevel::Normal): Complaint
    {
        return app(FileComplaint::class)->handle(
            $complainant,
            $level,
            array_map(fn (User|Department $party): array => $party instanceof Department
                ? ['type' => ComplaintPartyType::Department, 'id' => $party->id]
                : ['type' => ComplaintPartyType::Employee, 'id' => self::employeeOf($party)->id], $accused),
            'Subject text',
            'Description text',
        )->refresh();
    }
}
