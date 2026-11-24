<?php

declare(strict_types=1);

namespace Tests\Feature\Complaints\Core\Support;

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Modules\Complaints\Actions\FileComplaint;
use Modules\Complaints\Enums\ComplaintAccessAction;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\ComplaintPartyType;
use Modules\Complaints\Enums\ComplaintStatus;
use Modules\Complaints\Events\ComplaintFiled;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Services\ComplaintAccessLogger;
use Modules\Complaints\Services\ComplaintVisibilityService;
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
 *   OPS (top, no manager): $admin (a second hr-role holder, Administration & HR; also the director), $deputy
 *   (deputy_ceo), $opsWorker
 *   $ceo (ceo role, employee in GM), $sysadmin (no employee record)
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
        $w->admin = self::user($w->ops, ['hr']);
        $w->deputy = self::user($w->ops, ['deputy_ceo']);
        $w->opsWorker = self::user($w->ops);
        $w->ceo = self::user($w->gm, ['ceo']);

        $w->gm->update(['manager_employee_id' => $w->gmManager->employee_id]);
        $w->it->update(['manager_employee_id' => $w->itManager->employee_id]);
        $w->hrd->update(['manager_employee_id' => $w->hr->employee_id]);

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

    /**
     * V30: a complaint against the CEO can no longer be filed; those filed before V30 stay with the Deputy until closed.
     * Builds one exactly as FileComplaint wrote it under V2 (ceo_accused, the Deputy channel, the complainant's head
     * frozen as routing manager, the forced party row, the "filed" level change and access-log row, ComplaintFiled).
     * $accused: the CEO (employee party) or a department the CEO manages.
     */
    public static function legacyCeoComplaint(User $complainant, User|Department $accused, string $subject = 'Subject text', string $description = 'Description text'): Complaint
    {
        $employee = self::employeeOf($complainant);

        return DB::transaction(function () use ($complainant, $employee, $accused, $subject, $description): Complaint {
            $now = now()->toImmutable();
            $draft = new Complaint(['complainant_employee_id' => $employee->id, 'routing_department_id' => $employee->department_id]);
            $draft->setRelation('routingDepartment', $employee->department);
            $draft->setRelation('complainant', $employee);
            $routingManager = app(ComplaintVisibilityService::class)->walkRoutingManager($draft);

            $complaint = Complaint::query()->create([
                'number' => 'CMP-'.strtoupper(Str::random(4)).'-'.strtoupper(Str::random(4)),
                'complainant_employee_id' => $employee->id,
                'submitted_by_user_id' => $complainant->id,
                'routing_department_id' => $employee->department_id,
                'routing_manager_employee_id' => $routingManager?->id,
                'level' => ComplaintLevel::CeoAccused,
                'minimum_level' => ComplaintLevel::CeoAccused,
                'channel' => ComplaintChannel::DeputyCeo,
                'status' => ComplaintStatus::Open,
                'subject' => $subject,
                'description' => $description,
                'submitted_at' => $now,
                'due_at' => $now->addDays(14),
            ]);
            $complaint->parties()->create([
                'party_type' => $accused instanceof Department ? 'department' : 'employee',
                'employee_id' => $accused instanceof Department ? null : self::employeeOf($accused)->id,
                'department_id' => $accused instanceof Department ? $accused->id : null,
                'forced_level' => ComplaintLevel::CeoAccused, 'forced_reason' => 'ceo', 'created_at' => $now,
            ]);
            $complaint->levelChanges()->create([
                'from_level' => null, 'to_level' => ComplaintLevel::CeoAccused, 'from_channel' => null, 'to_channel' => ComplaintChannel::DeputyCeo,
                'actor_user_id' => $complainant->id, 'reason' => 'filed', 'occurred_at' => $now,
            ]);
            app(ComplaintAccessLogger::class)->record($complaint, $complainant, ComplaintAccessAction::Filed);
            ComplaintFiled::dispatch($complaint->id, $complainant->id);

            return $complaint->refresh();
        });
    }
}
