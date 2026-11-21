<?php

declare(strict_types=1);

namespace Modules\Complaints\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Modules\Complaints\Contracts\ComplaintVisibility;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Enums\ComplaintEvent;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\ComplaintPartyType;
use Modules\Complaints\Enums\ComplaintStatus;
use Modules\Complaints\Enums\ForcedLevelReason;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Models\ComplaintDelegation;
use Modules\Complaints\Models\ComplaintParty;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;

/**
 * The ONE implementation of who sees which complaint (Phase 5 plan §2). Handlers per channel:
 *  - department_manager (normal, before a forward / escalation): the CURRENT usable manager of the frozen routing
 *    department, walking up the tree past managers who are the complainant or a party, and never up to the CEO or
 *    the Deputy CEO (the complaint then goes to HR, Phase 9);
 *  - hr: active hr-role holders WITH a linked employee record, plus the designated Admin & HR director (also with an
 *    employee record); never an HR member inside the subtree of an accused manager (Phase 9);
 *  - ceo: active users with the ceo role, plus active CEO-recorded delegates;
 *  - deputy_ceo (complaints against the CEO, V2): active users with the deputy_ceo role (no delegates).
 * Party exclusion (live) beats every role; a handler who is the complainant gets the complainant view. Everything
 * else is hidden. The rules are evaluated in PHP over the (small) candidate set, so the list, count, detail and
 * recipient answers can never disagree.
 */
final readonly class ComplaintVisibilityService implements ComplaintVisibility
{
    public function __construct(private ComplaintSettings $settings) {}

    public function visibleTo(Builder $query, User $user): Builder
    {
        $handled = $this->handledIds($user);

        return $query->where(fn (Builder $visible) => $visible
            ->whereIn('id', $handled)
            ->when($user->employee_id !== null, fn (Builder $own) => $own->orWhere(fn (Builder $mine) => $mine
                ->where('complainant_employee_id', $user->employee_id)
                ->whereNotIn('id', $this->partyIds($user)))));
    }

    public function handledBy(Builder $query, User $user): Builder
    {
        return $query->whereIn('id', $this->handledIds($user));
    }

    public function canSee(User $user, Complaint $complaint): bool
    {
        return $this->viewerRole($user, $complaint) !== ViewerRole::None;
    }

    public function viewerRole(User $user, Complaint $complaint): ViewerRole
    {
        if (! $user->is_active) {
            return ViewerRole::None;
        }

        // A recorded disclosure is the ONE exception to the party exclusion (U1): after closing, the handler may let
        // an accused person (or the accused's manager) read the outcome: status + closing note only.
        if ($this->isDisclosedTo($user, $complaint)) {
            return ViewerRole::Disclosed;
        }

        // Party exclusion beats every other role.
        if ($this->isParty($user, $complaint)) {
            return ViewerRole::None;
        }

        if ($user->employee_id !== null && $user->employee_id === $complaint->complainant_employee_id) {
            return ViewerRole::Complainant;
        }

        return $this->isHandler($user, $complaint) ? ViewerRole::Handler : ViewerRole::None;
    }

    /** Closed, and the outcome was disclosed to the user's employee. */
    private function isDisclosedTo(User $user, Complaint $complaint): bool
    {
        return $user->employee_id !== null
            && $complaint->status === ComplaintStatus::Closed
            && $complaint->disclosures()->where('employee_id', $user->employee_id)->exists();
    }

    public function recipients(Complaint $complaint, ComplaintEvent $event): array
    {
        $users = match ($event) {
            ComplaintEvent::NeedsAttention => $this->handlers($complaint),
            ComplaintEvent::HandlerUpdate => $this->assignedOrHandlers($complaint),
            ComplaintEvent::ComplainantUpdate, ComplaintEvent::Closed => $this->complainantUsers($complaint),
            ComplaintEvent::Overdue => $this->overdueRecipients($complaint),
            ComplaintEvent::Disclosed => $this->disclosedUsers($complaint),
            ComplaintEvent::Unhandled => [], // sent by ComplaintNotifier::alertUnhandled() only
        };

        $unique = [];

        foreach ($users as $user) {
            // Disclosed people are (usually) parties: the disclosure is their one way in.
            $allowed = $event === ComplaintEvent::Disclosed ? $this->isDisclosedTo($user, $complaint) : ! $this->isParty($user, $complaint);

            if ($user->is_active && $allowed) {
                $unique[$user->id] = $user;
            }
        }

        return array_values($unique);
    }

    public function isParty(User $user, Complaint $complaint): bool
    {
        $employee = $user->employee;

        // The complainant is never a party of their own complaint (e.g. when accusing their own department).
        if ($employee === null || $employee->id === $complaint->complainant_employee_id) {
            return false;
        }

        foreach ($complaint->parties as $party) {
            if ($this->employeeIsParty($employee, $party)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every active user who may currently handle the complaint (not the complainant, not a party).
     *
     * @return list<User>
     */
    public function handlers(Complaint $complaint): array
    {
        $candidates = match ($complaint->channel) {
            // G-40: a legacy department-manager complaint (no frozen manager) is handled by HR now, never via the walk.
            ComplaintChannel::DepartmentManager => $complaint->exists && $complaint->routing_manager_employee_id === null
                ? $this->hrPoolFor($complaint)
                : array_filter([$this->routingManager($complaint)?->user]),
            ComplaintChannel::Hr => $this->hrPoolFor($complaint),
            ComplaintChannel::Ceo => $this->ceoOrDelegates($complaint),
            ComplaintChannel::DeputyCeo => $this->usersWithRoles([Role::DeputyCeo]),
        };

        $handlers = [];

        foreach ($candidates as $user) {
            if ($user->is_active && $user->employee_id !== $complaint->complainant_employee_id && ! $this->isParty($user, $complaint)) {
                $handlers[$user->id] = $user; // deduplicated: e.g. the director who also holds the hr role
            }
        }

        return array_values($handlers);
    }

    /**
     * The current manager handling a normal complaint: the nearest usable manager from the routing department up,
     * skipping the complainant and accused managers. Null when none, or when the walk reaches the CEO or the Deputy
     * CEO (a normal complaint never goes to them through the manager route): the complaint then goes to HR.
     */
    public function routingManager(Complaint $complaint): ?Employee
    {
        $walk = $this->walkRoutingManager($complaint);

        // G-07 / G-40: a filed complaint is handled only by the manager frozen at filing; someone who became the
        // manager later never gains access (the complaint is rerouted to HR instead, RerouteComplaintsOnManagerChange).
        if ($complaint->exists) {
            // A legacy row (NULL: filed before the column) is unfrozen: no department-manager access at all; HR handles
            // it (handlers()). Owner decision: no backfill.
            return $complaint->routing_manager_employee_id !== null && $walk?->id === $complaint->routing_manager_employee_id ? $walk : null;
        }

        return $walk;
    }

    /** The live walk from the routing department up (see routingManager()). */
    public function walkRoutingManager(Complaint $complaint): ?Employee
    {
        $department = $complaint->routingDepartment;
        $visited = [];

        while ($department instanceof Department && ! isset($visited[$department->id])) {
            $visited[$department->id] = true;
            $manager = $department->manager;
            $user = $manager?->user;

            if ($user !== null && ($user->hasRole(Role::Ceo->value) || $user->hasRole(Role::DeputyCeo->value))) {
                return null;
            }

            if ($manager !== null && $user !== null && $manager->isActive() && $user->is_active
                && $manager->id !== $complaint->complainant_employee_id
                && ! $this->isParty($user, $complaint)) {
                return $manager;
            }

            $department = $department->parent;
        }

        return null;
    }

    private function isHandler(User $user, Complaint $complaint): bool
    {
        foreach ($this->handlers($complaint) as $handler) {
            if ($handler->id === $user->id) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ids of the complaints $user currently handles. Candidates are narrowed per channel in SQL, then every rule is
     * applied through handlers() so lists and details agree.
     *
     * @return list<string>
     */
    private function handledIds(User $user): array
    {
        if (! $user->is_active) {
            return [];
        }

        $channels = [];

        if ($this->inHrPool($user)) {
            $channels[] = ComplaintChannel::Hr->value;
        }

        if ($this->inCeoChannel($user)) {
            $channels[] = ComplaintChannel::Ceo->value;
        }

        if ($user->hasRole(Role::DeputyCeo->value)) {
            $channels[] = ComplaintChannel::DeputyCeo->value;
        }

        $managed = $user->employee?->managedDepartmentSubtreeIds() ?? [];

        if ($channels === [] && $managed === []) {
            return [];
        }

        $candidates = Complaint::query()
            ->with(['parties.department', 'routingDepartment'])
            ->where(fn (Builder $query) => $query
                ->whereIn('channel', $channels)
                ->orWhere(fn (Builder $dm) => $dm
                    ->where('channel', ComplaintChannel::DepartmentManager->value)
                    ->whereIn('routing_department_id', $managed)))
            ->get();

        return array_values($candidates
            ->filter(fn (Complaint $complaint): bool => $user->employee_id !== $complaint->complainant_employee_id
                && ! $this->isParty($user, $complaint)
                && $this->isHandler($user, $complaint))
            ->map(fn (Complaint $complaint): string => $complaint->id)
            ->all());
    }

    public function partyComplaintIds(User $user): array
    {
        return $this->partyIds($user);
    }

    public function isPartyToOpenComplaintOf(User $user, Employee $complainant): bool
    {
        $complaints = Complaint::query()->with('parties.department')
            ->where('complainant_employee_id', $complainant->id)
            ->where('status', '!=', ComplaintStatus::Closed->value)
            ->get();

        foreach ($complaints as $complaint) {
            if ($this->isParty($user, $complaint)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> ids of the complaints where $user is an accused party */
    private function partyIds(User $user): array
    {
        $employee = $user->employee;

        if ($employee === null) {
            return [];
        }

        return array_values(ComplaintParty::query()
            ->with('department')
            ->whereHas('complaint', fn (Builder $complaint) => $complaint->where('complainant_employee_id', '!=', $employee->id))
            ->where(fn (Builder $query) => $query->where('employee_id', $employee->id)->orWhereNotNull('department_id'))
            ->get()
            ->filter(fn (ComplaintParty $party): bool => $this->employeeIsParty($employee, $party))
            ->map(fn (ComplaintParty $party): string => $party->complaint_id)
            ->unique()
            ->all());
    }

    /**
     * A person accused by name, or a member / the manager of an accused department (its whole subtree). An executive
     * seat holder (CEO, Deputy CEO) is NOT a party just because their record sits inside the department: only when
     * named, or as a manager in its subtree (owner decision #3, Phase 9).
     */
    private function employeeIsParty(Employee $employee, ComplaintParty $party): bool
    {
        if ($party->party_type === ComplaintPartyType::Employee) {
            return $party->employee_id === $employee->id;
        }

        $department = $party->department;

        if ($department === null) {
            return false;
        }

        $subtree = $department->subtreeIds();
        $manages = Department::query()->whereIn('id', $subtree)->where('manager_employee_id', $employee->id)->exists();

        if ($manages) {
            return true;
        }

        $user = $employee->user;
        $executive = $user !== null && $user->hasRole([Role::Ceo->value, Role::DeputyCeo->value]);

        return ! $executive && in_array($employee->department_id, $subtree, true);
    }

    /** The HR pool needs a linked employee record (closes the "stand-in account" hole, Phase 9). */
    private function inHrPool(User $user): bool
    {
        // G-02: the hr role is required, for the director too (director() already demands it).
        return $user->is_active && $user->employee_id !== null && $user->hasRole(Role::Hr->value);
    }

    private function inCeoChannel(User $user): bool
    {
        return $user->hasRole(Role::Ceo->value)
            || $this->activeCeoDelegations()->where('delegate_user_id', $user->id)->exists();
    }

    /**
     * CEO delegations in force today whose delegator is still active and still the CEO: a delegate loses access as
     * soon as the CEO who delegated is replaced or deactivated. A delegate who holds the Deputy CEO seat never counts
     * (it would merge the two seats, V20). (Owner delegations no longer exist, Phase 9.)
     *
     * @return Builder<ComplaintDelegation>
     */
    private function activeCeoDelegations(): Builder
    {
        return ComplaintDelegation::query()
            ->activeOn(now())
            ->where('channel', ComplaintChannel::Ceo->value)
            ->whereHas('delegator', fn (Builder $delegator) => $delegator
                ->where('is_active', true)
                ->whereHas('roles', fn (Builder $roles) => $roles->where('name', Role::Ceo->value)))
            ->whereDoesntHave('delegate', fn (Builder $delegate) => $delegate
                ->whereHas('roles', fn (Builder $roles) => $roles->where('name', Role::DeputyCeo->value)));
    }

    /**
     * HR-role holders and the director, with an employee record, minus HR members inside the department subtree
     * of an accused manager (a complaint against a manager stays hidden from HR staff who report to them).
     *
     * @return list<User>
     */
    private function hrPoolFor(Complaint $complaint): array
    {
        $users = $this->usersWithRoles([Role::Hr]);
        $director = $this->settings->director();
        $pool = array_filter($director === null ? $users : [...$users, $director], fn (User $user): bool => $user->employee_id !== null);
        $excluded = $this->accusedManagersSubtree($complaint);

        if ($excluded !== []) {
            $pool = array_filter($pool, fn (User $user): bool => ! in_array($user->employee?->department_id, $excluded, true));
        }

        // P-B01 / H-18: a confidential complaint is never seen by the complainant's own department head or the managers
        // above them, even when they hold hr (choosing "confidential" is how one keeps it from them).
        // G-40: a legacy (unfrozen) department-manager complaint handled by HR: "no department-manager access" covers a
        // manager who also holds hr, so the complainant's managers are left out there too.
        $legacy = $complaint->exists && $complaint->channel === ComplaintChannel::DepartmentManager && $complaint->routing_manager_employee_id === null;

        if ($complaint->level === ComplaintLevel::Confidential || $legacy) {
            // H-27: BOTH the complainant's head at filing (frozen; plus the current managers of the filing department
            // chain) and their current managers after a transfer are left out.
            $complainant = $complaint->complainant;
            $filingChain = $this->filingChainManagerIds($complaint);
            $pool = array_filter($pool, fn (User $user): bool => ! ($user->employee?->isManagerOf($complainant) ?? false)
                && ! in_array($user->employee_id, $filingChain, true));
        }

        return array_values($pool);
    }

    /**
     * The head frozen at filing plus the managers of the filing (routing) department and every department above it.
     *
     * @return list<string> employee ids
     */
    private function filingChainManagerIds(Complaint $complaint): array
    {
        $ids = $complaint->routing_manager_employee_id === null ? [] : [$complaint->routing_manager_employee_id];
        $department = $complaint->routingDepartment;
        $visited = [];

        while ($department instanceof Department && ! isset($visited[$department->id])) {
            $visited[$department->id] = true;

            if ($department->manager_employee_id !== null) {
                $ids[] = $department->manager_employee_id;
            }

            $department = $department->parent;
        }

        return array_values(array_unique($ids));
    }

    /** @return list<string> the departments (with their subtrees) managed by an employee accused by name */
    private function accusedManagersSubtree(Complaint $complaint): array
    {
        $accused = $complaint->parties
            ->filter(fn (ComplaintParty $party): bool => $party->party_type === ComplaintPartyType::Employee && $party->employee_id !== null)
            ->pluck('employee_id')
            ->all();

        if ($accused === []) {
            return [];
        }

        /** @var list<string> $managed */
        $managed = Department::query()->whereIn('manager_employee_id', $accused)->pluck('id')->all();

        return $managed === [] ? [] : Department::subtreeIdsOf($managed);
    }

    /**
     * V20: no active holder of the channel's executive seat (CEO for ceo, Deputy CEO for deputy_ceo): the complaint
     * waits for the seat to be filled instead of going to the other seat.
     */
    public function seatIsVacant(ComplaintChannel $channel): bool
    {
        $role = match ($channel) {
            ComplaintChannel::Ceo => Role::Ceo,
            ComplaintChannel::DeputyCeo => Role::DeputyCeo,
            default => null,
        };

        return $role !== null && $this->usersWithRoles([$role]) === [];
    }

    /**
     * The CEO plus their recorded delegates, EXCEPT on a complaint against the CEO or the Deputy CEO: such a
     * cross-check is never delegated (V20), so only the CEO handles it.
     *
     * @return list<User>
     */
    private function ceoOrDelegates(Complaint $complaint): array
    {
        $ceos = $this->usersWithRoles([Role::Ceo]);
        // G-01: the seat HOLDERS, active or not (a disabled Deputy is still the accused).
        $executives = User::query()->with('employee')
            ->whereHas('roles', fn (Builder $roles) => $roles->whereIn('name', [Role::Ceo->value, Role::DeputyCeo->value]))
            ->get();

        foreach ($executives as $executive) {
            if ($this->isParty($executive, $complaint)) {
                return $ceos;
            }
        }

        // H-25: a complaint filed against the Deputy / the CEO (frozen reason) stays a cross-check even after that
        // person loses the role: never delegated.
        foreach ($complaint->parties as $party) {
            if (in_array($party->forced_reason, [ForcedLevelReason::Ceo, ForcedLevelReason::DeputyCeo], true)) {
                return $ceos;
            }
        }

        $delegates = User::query()
            ->with('employee')
            ->where('is_active', true)
            ->whereIn('id', $this->activeCeoDelegations()->select('delegate_user_id'))
            ->get()
            ->filter(fn (User $delegate): bool => self::eligibleCeoDelegate($delegate)) // re-checked live
            ->all();

        return [...$ceos, ...array_values($delegates)];
    }

    /**
     * A CEO complaint delegate: an active account WITH an employee record (so the party exclusion applies), never Admin
     * & HR staff (the hr role, the director, or a member of an is_admin_hr department subtree) and never a system admin
     * (G-08b): very confidential complaints never go through Administration & HR (PDF §5). A role or move later cuts
     * the access at once.
     */
    public static function eligibleCeoDelegate(User $delegate): bool
    {
        $employee = $delegate->employee;

        return $delegate->is_active && $employee !== null
            && ! $delegate->hasRole(Role::SystemAdmin->value) // G-08b: a system admin never sees complaint content
            && ! app(LevelResolver::class)->isAdminHrStaff($employee);
    }

    /**
     * @param  list<Role>  $roles
     * @return list<User>
     */
    private function usersWithRoles(array $roles): array
    {
        $names = array_map(fn (Role $role): string => $role->value, $roles);

        return array_values(User::query()
            ->where('is_active', true)
            ->whereHas('roles', fn (Builder $query) => $query->whereIn('name', $names))
            ->get()
            ->all());
    }

    /**
     * Overdue N / CF: the Admin & HR director when they can handle it, else the whole current pool (nobody escalated
     * complaint sits unnoticed). VC / OW: their handlers (a reminder). Never the CEO for N / CF.
     *
     * @return list<User>
     */
    private function overdueRecipients(Complaint $complaint): array
    {
        $handlers = $this->handlers($complaint);

        if (! in_array($complaint->level, [ComplaintLevel::Normal, ComplaintLevel::Confidential], true)) {
            return $handlers;
        }

        $director = $this->settings->director();

        foreach ($handlers as $handler) {
            if ($handler->id === $director?->id) {
                return [$handler];
            }
        }

        return $handlers;
    }

    /** @return list<User> */
    private function assignedOrHandlers(Complaint $complaint): array
    {
        $handlers = $this->handlers($complaint);
        $assigned = array_values(array_filter($handlers, fn (User $user): bool => $user->id === $complaint->handler_user_id));

        return $assigned !== [] ? $assigned : $handlers;
    }

    /** @return list<User> */
    private function complainantUsers(Complaint $complaint): array
    {
        $user = $complaint->complainant->user;

        return $user === null ? [] : [$user];
    }

    /** @return list<User> */
    private function disclosedUsers(Complaint $complaint): array
    {
        /** @var Collection<int, User> $users */
        $users = User::query()
            ->where('is_active', true)
            ->whereIn('employee_id', $complaint->disclosures()->select('employee_id'))
            ->get();

        return array_values($users->all());
    }
}
