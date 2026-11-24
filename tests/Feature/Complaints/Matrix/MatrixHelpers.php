<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Modules\Complaints\Actions\CloseComplaint;
use Modules\Complaints\Actions\CreateComplaintDelegation;
use Modules\Complaints\Actions\FileComplaint;
use Modules\Complaints\Actions\ForwardComplaint;
use Modules\Complaints\Actions\ProcessOverdueComplaints;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\ComplaintPartyType;
use Modules\Complaints\Models\Complaint;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Shared\Services\Settings;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

/*
| Organisation for the complaints visibility matrix. Prefixed `cmx`.
|
|   D0 (root, manager M0)
|   ├── D1  manager M1 · complainant P · colleague Q
|   ├── D2  manager M2 · colleague X (the accused for N / C / VC)
|   ├── DH  is_admin_hr · manager MH · hr H1 · hr Y (the accused for VF) · hr A1 · director DIR (hr, setting)
|   └── DE  manager = the CEO · deputy_ceo (the accused for DF, the handler for CA) · CEO delegate · system_admin
|
| Every person is a user with an employee record and the `employee` role plus their own role(s).
*/

if (! function_exists('cmxOrg')) {
    /**
     * @return array{departments: array<string, Department>, users: array<string, User>}
     */
    function cmxOrg(): array
    {
        $d0 = Department::factory()->create(['name_en' => 'Company']);
        $departments = [
            'D0' => $d0,
            'D1' => Department::factory()->childOf($d0)->create(['name_en' => 'Sales']),
            'D2' => Department::factory()->childOf($d0)->create(['name_en' => 'Warehouse']),
            'DH' => Department::factory()->childOf($d0)->create(['name_en' => 'Administration & HR', 'is_admin_hr' => true]),
            'DE' => Department::factory()->childOf($d0)->create(['name_en' => 'Executive office']),
        ];

        $users = [
            'M0' => cmxUser($departments['D0']),
            'M1' => cmxUser($departments['D1']),
            'P' => cmxUser($departments['D1']),
            'Q' => cmxUser($departments['D1']),
            'M2' => cmxUser($departments['D2']),
            'X' => cmxUser($departments['D2']),
            'MH' => cmxUser($departments['DH']),
            'H1' => cmxUser($departments['DH'], Role::Hr),
            'Y' => cmxUser($departments['DH'], Role::Hr),
            'A1' => cmxUser($departments['DH'], Role::Hr),
            // The Admin & HR director (setting complaints_escalation_user_id): an hr user.
            'DIR' => cmxUser($departments['DH'], Role::Hr),
            'CEO' => cmxUser($departments['DE'], Role::Ceo),
            'DEP' => cmxUser($departments['DE'], Role::DeputyCeo),
            'CD' => cmxUser($departments['DE']),
            'SA' => cmxUser($departments['DE'], Role::SystemAdmin),
        ];

        foreach (['D0' => 'M0', 'D1' => 'M1', 'D2' => 'M2', 'DH' => 'MH', 'DE' => 'CEO'] as $department => $manager) {
            $departments[$department]->update(['manager_employee_id' => $users[$manager]->employee_id]);
        }

        app(Settings::class)->set('complaints_escalation_user_id', $users['DIR']->id);

        // Recorded delegation, active today: the CEO → CD (very confidential channel; the only delegable one).
        app(CreateComplaintDelegation::class)->handle($users['CEO'], ComplaintChannel::Ceo, $users['CD'], now()->startOfDay(), now()->addMonths(3), 'Matrix');

        return ['departments' => $departments, 'users' => $users];
    }

    function cmxUser(Department $department, Role ...$roles): User
    {
        $employee = Employee::factory()->inDepartment($department)->create();
        $user = User::factory()->forEmployee($employee)->create();
        $user->assignRole([Role::Employee->value, ...array_map(fn (Role $role): string => $role->value, $roles)]);

        return $user;
    }

    /**
     * The user behind a matrix row in a given level's scenario, or null when the row is the same person as another
     * row ('-' in the dataset).
     *
     * @param  array{departments: array<string, Department>, users: array<string, User>}  $org
     */
    function cmxViewer(array $org, string $level, string $viewer): ?User
    {
        $u = $org['users'];

        $key = match ($viewer) {
            'complainant' => 'P',
            'accused' => cmxAccusedKey($level),
            'complainant_manager' => $level === 'CF' ? null : 'M1',
            'accused_manager' => match ($level) {
                'CF', 'CA' => 'M0',
                'VF' => 'MH',
                'DF' => null, // the CEO (the Executive office's manager): the ceo row
                default => 'M2',
            },
            'colleague' => 'Q',
            'hr' => 'H1',
            'hr2' => 'A1',
            'director' => 'DIR',
            'ceo' => $level === 'CA' ? null : 'CEO',
            'deputy_ceo' => $level === 'DF' ? null : 'DEP',
            'ceo_delegate' => 'CD',
            'system_admin' => 'SA',
        };

        return $key === null ? null : $u[$key];
    }

    /** Who the complaint is against in each level's scenario. */
    function cmxAccusedKey(string $level): string
    {
        return match ($level) {
            'CF' => 'M1',   // the complainant's manager → forced confidential
            'VF' => 'Y',    // an HR staff member → forced very confidential
            'DF' => 'DEP',  // the Deputy CEO → forced very confidential (the CEO handles it)
            'CA' => 'CEO',  // the CEO → ceo_accused (the Deputy CEO alone)
            default => 'X', // a colleague in another department; the level is the complainant's choice
        };
    }

    /** The level the complainant picks (forced levels are applied by the system on top of it). */
    function cmxChosenLevel(string $level): ComplaintLevel
    {
        return match ($level) {
            'C' => ComplaintLevel::Confidential,
            'VC' => ComplaintLevel::VeryConfidential,
            default => ComplaintLevel::Normal,
        };
    }

    /** The level the system must end up with. */
    function cmxEffectiveLevel(string $level): ComplaintLevel
    {
        return match ($level) {
            'N' => ComplaintLevel::Normal,
            'C', 'CF' => ComplaintLevel::Confidential,
            'VC', 'VF', 'DF' => ComplaintLevel::VeryConfidential,
            'CA' => ComplaintLevel::CeoAccused,
        };
    }

    /** The user who handles (and closes) the complaint at its level in the given state. */
    function cmxHandlerKey(string $level, string $state): string
    {
        return match ($level) {
            'N' => in_array($state, ['forwarded', 'escalated'], true) ? 'H1' : 'M1',
            'C', 'CF' => 'H1',
            'VC', 'VF', 'DF' => 'CEO',
            'CA' => 'DEP',
        };
    }

    /**
     * Files the scenario's complaint as P against the level's accused, then moves it to $state with the real Actions
     * (so routing, forced levels, escalation and disclosure are exercised end to end).
     *
     * @param  array{departments: array<string, Department>, users: array<string, User>}  $org
     */
    function cmxScenario(array $org, string $level, string $state): Complaint
    {
        $u = $org['users'];
        $accused = $u[cmxAccusedKey($level)]->employee_id;

        // V30: a complaint against the CEO can't be filed any more; the CA cells use one filed before V30 (with the Deputy).
        $complaint = $level === 'CA'
            ? CoreWorld::legacyCeoComplaint($u['P'], $u['CEO'], 'Matrix subject', 'Matrix description: secret content')
            : app(FileComplaint::class)->handle(
                $u['P'],
                cmxChosenLevel($level),
                [['type' => ComplaintPartyType::Employee, 'id' => (string) $accused]],
                'Matrix subject',
                'Matrix description: secret content',
            );

        expect($complaint->level)->toBe(cmxEffectiveLevel($level));

        if ($state === 'forwarded') {
            $complaint = app(ForwardComplaint::class)->handle($complaint, $u['M1']);
        }

        if ($state === 'escalated') {
            test()->travelTo(now()->addDays(30));
            app(ProcessOverdueComplaints::class)->handle();
            $complaint->refresh();
            expect($complaint->escalated_at)->not->toBeNull();
        }

        if (in_array($state, ['closed', 'disclosed'], true)) {
            $complaint = app(CloseComplaint::class)->handle(
                $complaint,
                $u[cmxHandlerKey($level, $state)],
                'Matrix closing note',
                $state === 'disclosed' ? [(string) $accused] : [],
            );
        }

        return $complaint->refresh();
    }

    function cmxActingAs(User $user): User
    {
        Sanctum::actingAs($user);

        return $user;
    }
}
