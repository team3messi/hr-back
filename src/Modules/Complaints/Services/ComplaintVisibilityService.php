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
 *    department, walking up the tree past managers who are the complainant or a party;
 *  - administration: active users with the hr or administration role, plus the designated Admin & HR director;
 *  - ceo: active users with the ceo role, plus active CEO-recorded delegates;
 *  - owner: active users with the owner role, plus active owner-recorded delegates.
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
            ComplaintChannel::DepartmentManager => array_filter([$this->routingManager($complaint)?->user]),
            ComplaintChannel::Administration => $this->administrationPool(),
            ComplaintChannel::Ceo => $this->roleOrDelegates(Role::Ceo, ComplaintChannel::Ceo),
            ComplaintChannel::Owner => $this->roleOrDelegates(Role::Owner, ComplaintChannel::Owner),
        };

        $handlers = [];

        foreach ($candidates as $user) {
            if ($user->is_active && $user->employee_id !== $complaint->complainant_employee_id && ! $this->isParty($user, $complaint)) {
                $handlers[$user->id] = $user; // deduplicated: e.g. the director who also holds the administration role
            }
        }

        return array_values($handlers);
    }

    /**
     * The current manager handling a normal complaint: the nearest usable manager from the routing department up,
     * skipping the complainant and accused managers. Null when none (the complaint then goes to Administration).
     */
    public function routingManager(Complaint $complaint): ?Employee
    {
        $department = $complaint->routingDepartment;
        $visited = [];

        while ($department instanceof Department && ! isset($visited[$department->id])) {
            $visited[$department->id] = true;
            $manager = $department->manager;
            $user = $manager?->user;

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

        if ($this->inAdministrationPool($user)) {
            $channels[] = ComplaintChannel::Administration->value;
        }

        if ($this->inChannel($user, Role::Ceo, ComplaintChannel::Ceo)) {
            $channels[] = ComplaintChannel::Ceo->value;
        }

        if ($this->inChannel($user, Role::Owner, ComplaintChannel::Owner)) {
            $channels[] = ComplaintChannel::Owner->value;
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

    /** A person accused by name, or a member / the manager of an accused department (its whole subtree). */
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

        return in_array($employee->department_id, $subtree, true)
            || Department::query()->whereIn('id', $subtree)->where('manager_employee_id', $employee->id)->exists();
    }

    private function inAdministrationPool(User $user): bool
    {
        return $user->is_active && ($user->hasRole(Role::Hr->value) || $user->hasRole(Role::Administration->value)
            || $user->id === $this->settings->director()?->id);
    }

    private function inChannel(User $user, Role $role, ComplaintChannel $channel): bool
    {
        return $user->hasRole($role->value)
            || $this->activeDelegations($role, $channel)->where('delegate_user_id', $user->id)->exists();
    }

    /**
     * Delegations in force today whose delegator is still active and still holds the channel's role: a delegate
     * loses access as soon as the CEO / owner who delegated is replaced or deactivated.
     *
     * @return Builder<ComplaintDelegation>
     */
    private function activeDelegations(Role $role, ComplaintChannel $channel): Builder
    {
        return ComplaintDelegation::query()
            ->activeOn(now())
            ->where('channel', $channel->value)
            ->whereHas('delegator', fn (Builder $delegator) => $delegator
                ->where('is_active', true)
                ->whereHas('roles', fn (Builder $roles) => $roles->where('name', $role->value)));
    }

    /** @return list<User> */
    private function administrationPool(): array
    {
        $users = $this->usersWithRoles([Role::Hr, Role::Administration]);
        $director = $this->settings->director();

        return $director === null ? $users : [...$users, $director];
    }

    /** @return list<User> */
    private function roleOrDelegates(Role $role, ComplaintChannel $channel): array
    {
        $delegates = User::query()
            ->where('is_active', true)
            ->whereIn('id', $this->activeDelegations($role, $channel)->select('delegate_user_id'))
            ->get()
            ->all();

        return [...$this->usersWithRoles([$role]), ...array_values($delegates)];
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
