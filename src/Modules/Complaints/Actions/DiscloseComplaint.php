<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Complaints\Enums\ComplaintAccessAction;
use Modules\Complaints\Enums\ComplaintPartyType;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Events\ComplaintDisclosed;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Models\ComplaintParty;
use Modules\Complaints\Services\ComplaintAccessLogger;
use Modules\Complaints\Services\ComplaintLock;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;

/**
 * After closing, a handler discloses the OUTCOME (status + closing note only; never the complainant, messages or
 * attachments) to chosen people: an accused employee, a member or the manager of an accused department, or the
 * manager of an accused employee's department. Logged; the disclosed people get a content-free notice.
 */
final readonly class DiscloseComplaint
{
    public function __construct(
        private ComplaintLock $locks,
        private ComplaintAccessLogger $log,
    ) {}

    /** @param  list<string>  $employeeIds */
    public function handle(Complaint $complaint, User $actor, array $employeeIds): Complaint
    {
        return DB::transaction(function () use ($complaint, $actor, $employeeIds): Complaint {
            $complaint = $this->locks->lock($complaint);
            $this->locks->require($actor, $complaint, ViewerRole::Handler);

            if (! $complaint->isClosed()) {
                throw ValidationException::withMessages(['complaint' => __('complaints.disclose_after_closing')]);
            }

            $this->apply($complaint, $actor, $employeeIds);

            return $complaint;
        });
    }

    /**
     * Records the disclosures (inside the caller's transaction, the complaint already closed and locked).
     *
     * @param  list<string>  $employeeIds
     */
    public function apply(Complaint $complaint, User $actor, array $employeeIds): void
    {
        $allowed = $this->allowedEmployeeIds($complaint);
        $employeeIds = array_values(array_unique($employeeIds));

        foreach ($employeeIds as $index => $employeeId) {
            if (! in_array($employeeId, $allowed, true)) {
                throw ValidationException::withMessages(["disclose_to.{$index}" => __('complaints.disclose_not_allowed')]);
            }
        }

        $new = array_values(array_diff($employeeIds, $complaint->disclosures()->pluck('employee_id')->all()));

        foreach ($new as $employeeId) {
            $complaint->disclosures()->create(['employee_id' => $employeeId, 'disclosed_by_user_id' => $actor->id, 'disclosed_at' => now()]);
        }

        if ($new !== []) {
            $this->log->record($complaint, $actor, ComplaintAccessAction::Disclosed, ['employee_ids' => $new]);
            ComplaintDisclosed::dispatch($complaint->id, $actor->id);
        }
    }

    /** @return list<string> accused employees, members and managers of accused departments, managers of accused employees */
    private function allowedEmployeeIds(Complaint $complaint): array
    {
        $ids = [];

        foreach ($complaint->parties as $party) {
            $ids = [...$ids, ...$this->forParty($party)];
        }

        return array_values(array_unique(array_diff($ids, [$complaint->complainant_employee_id])));
    }

    /** @return list<string> */
    private function forParty(ComplaintParty $party): array
    {
        if ($party->party_type === ComplaintPartyType::Employee) {
            $employee = $party->employee;
            $manager = $employee?->department->manager_employee_id;

            return array_values(array_filter([$party->employee_id, $manager], is_string(...)));
        }

        $subtree = $party->department?->subtreeIds() ?? [];

        /** @var list<string> $members */
        $members = Employee::query()->whereIn('department_id', $subtree)->pluck('id')->all();
        /** @var list<string> $managers */
        $managers = Department::query()->whereIn('id', $subtree)->whereNotNull('manager_employee_id')->pluck('manager_employee_id')->all();

        return [...$members, ...$managers];
    }
}
