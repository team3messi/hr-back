<?php

declare(strict_types=1);

namespace Modules\Complaints\Contracts;

use Illuminate\Database\Eloquent\Builder;
use Modules\Complaints\Enums\ComplaintEvent;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Models\Complaint;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;

/**
 * THE single source of truth for who sees which complaint (complaint visibility rules). Every list, count, dashboard,
 * attachment download, access-log read and notification MUST go through it. Party exclusion beats every role;
 * anything not explicitly allowed is hidden (404, absent from lists / counts / notifications).
 */
interface ComplaintVisibility
{
    /**
     * Restricts $query to the complaints $user may LIST: as complainant or current handler. Disclosed people see a
     * complaint's detail only (viewerRole() = Disclosed), never in lists or counts.
     *
     * @param  Builder<Complaint>  $query
     * @return Builder<Complaint>
     */
    public function visibleTo(Builder $query, User $user): Builder;

    /**
     * Restricts $query to the complaints $user currently HANDLES (current channel, not party, not complainant):
     * the "to handle" list and every handler-side count / dashboard.
     *
     * @param  Builder<Complaint>  $query
     * @return Builder<Complaint>
     */
    public function handledBy(Builder $query, User $user): Builder;

    public function canSee(User $user, Complaint $complaint): bool;

    public function viewerRole(User $user, Complaint $complaint): ViewerRole;

    /**
     * Who must be notified of $event (active users only, deduplicated, never a party, never outside the rules).
     *
     * @return list<User>
     */
    public function recipients(Complaint $complaint, ComplaintEvent $event): array;

    /** Whether $user is an accused party of $complaint (live check: person, member of an accused department, …). */
    public function isParty(User $user, Complaint $complaint): bool;

    /**
     * Ids of the complaints where $user is an accused party (not their own complaints).
     *
     * @return list<string>
     */
    public function partyComplaintIds(User $user): array;

    /**
     * H-01: whether $user is an accused party (by name, as a member of an accused department, or as a manager in its
     * subtree; the same rules as everywhere, active or not) of any OPEN complaint filed by $complainant.
     */
    public function isPartyToOpenComplaintOf(User $user, Employee $complainant): bool;
}
