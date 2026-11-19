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

/*
| Organisation for the Phase 5 visibility matrix (worker 4). Prefixed `cmx`.
|
|   D0 (root, manager M0) · owner · owner delegate
|   ├── D1  manager M1 · complainant P · colleague Q
|   ├── D2  manager M2 · colleague X (the accused for N / C / VC)
|   ├── DH  is_admin_hr · manager MH · hr H1 · hr Y (the accused for VF) · administration A1 · director DIR (setting)
|   └── DE  manager = the CEO · deputy_ceo · CEO delegate · auditor · system_admin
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
            'A1' => cmxUser($departments['DH'], Role::Administration),
            // The Admin & HR director (setting complaints_escalation_user_id): must be an hr / administration user.
            'DIR' => cmxUser($departments['DH'], Role::Administration),
            'CEO' => cmxUser($departments['DE'], Role::Ceo),
            'DEP' => cmxUser($departments['DE'], Role::DeputyCeo),
            'CD' => cmxUser($departments['DE']),
            'AU' => cmxUser($departments['DE'], Role::Auditor),
            'SA' => cmxUser($departments['DE'], Role::SystemAdmin),
            // The owner and their delegate sit at the root, outside the Executive office (so accusing it doesn't make
            // the owner a party).
            'OWN' => cmxUser($departments['D0'], Role::Owner),
            'OD' => cmxUser($departments['D0']),
        ];

        foreach (['D0' => 'M0', 'D1' => 'M1', 'D2' => 'M2', 'DH' => 'MH', 'DE' => 'CEO'] as $department => $manager) {
            $departments[$department]->update(['manager_employee_id' => $users[$manager]->employee_id]);
        }

        app(Settings::class)->set('complaints_escalation_user_id', $users['DIR']->id);

        // Recorded delegations, active today: the CEO → CD (very confidential channel), the owner → OD (owner channel).
        app(CreateComplaintDelegation::class)->handle($users['CEO'], ComplaintChannel::Ceo, $users['CD'], now()->startOfDay(), now()->addMonths(3), 'Matrix');
        app(CreateComplaintDelegation::class)->handle($users['OWN'], ComplaintChannel::Owner, $users['OD'], now()->startOfDay(), now()->addMonths(3), 'Matrix');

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
                'CF', 'OW' => 'M0',
                'VF' => 'MH',
                default => 'M2',
            },
            'colleague' => 'Q',
            'hr' => 'H1',
            'administration' => 'A1',
            'director' => 'DIR',
            'ceo' => $level === 'OW' ? null : 'CEO',
            'deputy_ceo' => 'DEP',
            'ceo_delegate' => 'CD',
            'auditor' => 'AU',
            'system_admin' => 'SA',
            'owner' => 'OWN',
            'owner_delegate' => 'OD',
        };

        return $key === null ? null : $u[$key];
    }

    /** Who the complaint is against in each level's scenario. */
    function cmxAccusedKey(string $level): string
    {
        return match ($level) {
            'CF' => 'M1',   // the complainant's manager → forced confidential
            'VF' => 'Y',    // an HR staff member → forced very confidential
            'OW' => 'CEO',  // the CEO → owner channel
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
            'VC', 'VF' => ComplaintLevel::VeryConfidential,
            'OW' => ComplaintLevel::Owner,
        };
    }

    /** The user who handles (and closes) the complaint at its level in the given state. */
    function cmxHandlerKey(string $level, string $state): string
    {
        return match ($level) {
            'N' => in_array($state, ['forwarded', 'escalated'], true) ? 'H1' : 'M1',
            'C', 'CF' => 'H1',
            'VC', 'VF' => 'CEO',
            'OW' => 'OWN',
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

        $complaint = app(FileComplaint::class)->handle(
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
