<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions\AccessLog;

use Modules\Complaints\Contracts\ComplaintVisibility;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Models\ComplaintAccessLog;
use Modules\Identity\Models\User;

/**
 * CP1 + V15 for the Deputy CEO's OVERSIGHT: for every complaint on which $viewer is NOT a current handler, returns what
 * must be masked: the complainant's user id, the user ids of people disclosed to, and the accused users who appear in
 * the entries. The entry then hides the complaint id (an opaque reference instead), its level / channel (meta dropped)
 * and those people. Complaints the viewer handles are not masked.
 */
final readonly class ResolveAccessLogMasking
{
    public function __construct(private ComplaintVisibility $visibility) {}

    /**
     * @param  iterable<ComplaintAccessLog>  $entries
     * @return array<string, array{complainant: string|null, disclosed: list<string>, accused: list<string>}> complaint id → users to mask
     */
    public function handle(User $viewer, iterable $entries): array
    {
        /** @var array<string, list<string>> $actors complaint id → user ids acting in the entries */
        $actors = [];
        $userIds = [];

        foreach ($entries as $entry) {
            if ($entry->complaint_id === null) {
                continue; // a delegation entry (G-19): no complaint, nothing to mask
            }

            $actors[$entry->complaint_id] ??= [];

            if ($entry->user_id !== null) {
                $actors[$entry->complaint_id][] = $entry->user_id;
                $userIds[] = $entry->user_id;
            }
        }

        $masks = [];
        $complaints = Complaint::query()->with(['parties.department', 'routingDepartment', 'complainant', 'disclosures'])->whereKey(array_keys($actors))->get();
        $users = User::query()->with('employee')->whereKey(array_values(array_unique($userIds)))->get()->keyBy('id');

        foreach ($complaints as $complaint) {
            if ($this->visibility->viewerRole($viewer, $complaint) === ViewerRole::Handler) {
                continue;
            }

            $disclosedEmployees = $complaint->disclosures->pluck('employee_id')->all();

            /** @var list<string> $disclosed */
            $disclosed = $disclosedEmployees === [] ? [] : User::query()->whereIn('employee_id', $disclosedEmployees)->pluck('id')->all();

            $accused = [];

            foreach (array_unique($actors[$complaint->id] ?? []) as $userId) {
                $user = $users->get($userId);

                if ($user instanceof User && $this->visibility->isParty($user, $complaint)) {
                    $accused[] = $userId;
                }
            }

            $masks[$complaint->id] = ['complainant' => $complaint->submitted_by_user_id, 'disclosed' => $disclosed, 'accused' => $accused];
        }

        return $masks;
    }
}
