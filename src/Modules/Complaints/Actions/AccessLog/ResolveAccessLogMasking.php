<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions\AccessLog;

use Modules\Complaints\Contracts\ComplaintVisibility;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Models\ComplaintAccessLog;
use Modules\Identity\Models\User;

/**
 * CP1 for the owner's OVERSIGHT: who complained (and who was disclosed to, i.e. accused) is visible to the complaint's
 * handlers only. For every complaint on which $viewer is NOT a current handler, returns what must be masked:
 * the complainant's user id and the user ids of people disclosed to. Handlers' own complaints are not masked.
 */
final readonly class ResolveAccessLogMasking
{
    public function __construct(private ComplaintVisibility $visibility) {}

    /**
     * @param  iterable<ComplaintAccessLog>  $entries
     * @return array<string, array{complainant: string|null, disclosed: list<string>}> complaint id → users to mask
     */
    public function handle(User $viewer, iterable $entries): array
    {
        $ids = [];

        foreach ($entries as $entry) {
            $ids[$entry->complaint_id] = true;
        }

        $masks = [];
        $complaints = Complaint::query()->with(['parties.department', 'routingDepartment', 'complainant', 'disclosures'])->whereKey(array_keys($ids))->get();

        foreach ($complaints as $complaint) {
            if ($this->visibility->viewerRole($viewer, $complaint) === ViewerRole::Handler) {
                continue;
            }

            $disclosedEmployees = $complaint->disclosures->pluck('employee_id')->all();

            /** @var list<string> $disclosed */
            $disclosed = $disclosedEmployees === [] ? [] : User::query()->whereIn('employee_id', $disclosedEmployees)->pluck('id')->all();

            $masks[$complaint->id] = ['complainant' => $complaint->submitted_by_user_id, 'disclosed' => $disclosed];
        }

        return $masks;
    }
}
