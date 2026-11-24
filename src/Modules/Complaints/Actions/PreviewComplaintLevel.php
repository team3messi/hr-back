<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions;

use Illuminate\Validation\ValidationException;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\ComplaintPartyType;
use Modules\Complaints\Enums\ForcedLevelReason;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Services\LevelResolver;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Organization\Models\Department;

/**
 * The minimum level forced by a list of accused (1–5, distinct), so the form can show it before filing.
 * Also used by FileComplaint and the live re-check on a raise.
 */
final readonly class PreviewComplaintLevel
{
    public const int MAX_ACCUSED = 5;

    public function __construct(private LevelResolver $resolver) {}

    /**
     * @param  list<array{type: ComplaintPartyType, id: string}>  $accused
     * @return array{minimum_level: ComplaintLevel}
     */
    public function handle(Employee $complainant, array $accused): array
    {
        return ['minimum_level' => $this->resolve($complainant, $accused)['minimum_level']];
    }

    /**
     * @param  list<array{type: ComplaintPartyType, id: string}>  $accused
     * @return array{minimum_level: ComplaintLevel, parties: list<array{party_type: ComplaintPartyType, employee_id: string|null, department_id: string|null, forced_level: ComplaintLevel, forced_reason: ForcedLevelReason}>}
     */
    public function resolve(Employee $complainant, array $accused): array
    {
        if ($accused === [] || count($accused) > self::MAX_ACCUSED) {
            throw ValidationException::withMessages(['accused' => __('complaints.accused_count', ['max' => self::MAX_ACCUSED])]);
        }

        $parties = [];
        $seen = [];
        $targets = [];

        foreach ($accused as $index => $entry) {
            $key = $entry['type']->value.':'.$entry['id'];

            if (isset($seen[$key])) {
                throw ValidationException::withMessages(["accused.{$index}.id" => __('complaints.accused_duplicate')]);
            }

            $seen[$key] = true;
            $target = $entry['type'] === ComplaintPartyType::Employee
                ? Employee::query()->whereKey($entry['id'])->where('status', 'active')->first()
                : Department::query()->whereKey($entry['id'])->first();

            if ($target === null) {
                throw ValidationException::withMessages(["accused.{$index}.id" => __('complaints.accused_unknown')]);
            }

            // V30: complaints against the CEO are not supported: neither the CEO (whoever holds the seat now) nor a
            // department the CEO manages may be named. Checked before anything is stored or sent.
            if ($this->resolver->namesTheCeo($complainant, $target)) {
                throw ValidationException::withMessages(["accused.{$index}.id" => __('complaints.ceo_not_accusable')]);
            }

            $targets[] = $target;
            $forced = $this->resolver->forParty($complainant, $entry['type'], $target);

            $parties[] = [
                'party_type' => $entry['type'],
                'employee_id' => $target instanceof Employee ? $target->id : null,
                'department_id' => $target instanceof Department ? $target->id : null,
                'forced_level' => $forced['level'],
                'forced_reason' => $forced['reason'],
            ];
        }

        // G-17 (owner decision (a)): naming both the CEO and the Deputy CEO is refused, whatever the seats' state and
        // whatever other rule tagged them (e.g. a Deputy inside Admin & HR): the SEATS are recognised directly, by name
        // or as a manager inside an accused department.
        if ($this->involvesSeat($targets, Role::Ceo) && $this->involvesSeat($targets, Role::DeputyCeo)) {
            throw ValidationException::withMessages(['accused' => __('complaints.contact_management')]);
        }

        return [
            'minimum_level' => ComplaintLevel::strictest(...array_map(fn (array $party): ComplaintLevel => $party['forced_level'], $parties)),
            'parties' => $parties,
        ];
    }

    /**
     * G-09 / H-06: the level an open complaint must have NOW: the strictest of its level, its frozen minimum and what
     * each accused forces today (raise only). Party by party: an accused who left (terminated, deleted department)
     * keeps the level frozen at filing, and never switches the live check off for the other accused.
     */
    public function liveLevel(Complaint $complaint): ComplaintLevel
    {
        $levels = [$complaint->level, $complaint->minimum_level];

        foreach ($complaint->parties as $party) {
            $target = $party->party_type === ComplaintPartyType::Employee
                ? Employee::query()->whereKey($party->employee_id)->where('status', 'active')->first()
                : Department::query()->whereKey($party->department_id)->first();

            if ($target === null) {
                $levels[] = $party->forced_level;

                continue;
            }

            try {
                $levels[] = $this->resolver->forParty($complaint->complainant, $party->party_type, $target)['level'];
            } catch (ValidationException) {
                $levels[] = $party->forced_level;
            }
        }

        return ComplaintLevel::strictest(...$levels);
    }

    /** @param  list<Employee|Department>  $targets  an accused holding $seat (active or not), by name or as a manager in an accused department */
    private function involvesSeat(array $targets, Role $seat): bool
    {
        $holders = Employee::query()->withTrashed()
            ->whereHas('user', fn ($user) => $user->whereHas('roles', fn ($roles) => $roles->where('name', $seat->value)))
            ->pluck('id')->all();

        if ($holders === []) {
            return false;
        }

        foreach ($targets as $target) {
            if ($target instanceof Employee && in_array($target->id, $holders, true)) {
                return true;
            }

            if ($target instanceof Department && Department::query()->whereIn('id', $target->subtreeIds())->whereIn('manager_employee_id', $holders)->exists()) {
                return true;
            }
        }

        return false;
    }
}
