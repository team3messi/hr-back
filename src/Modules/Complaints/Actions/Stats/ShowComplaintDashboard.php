<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions\Stats;

use Modules\Complaints\Contracts\ComplaintVisibility;
use Modules\Complaints\Enums\ComplaintStatus;
use Modules\Complaints\Models\Complaint;
use Modules\Identity\Models\User;

/**
 * Dashboard counters for the signed-in user, computed ONLY through ComplaintVisibility:
 * - handling: complaints they currently handle (open, in progress, overdue): a department manager counts only the
 *   normal complaints routed to them, Administration/HR never very confidential or owner complaints, the CEO never
 *   normal or confidential ones (plan §2);
 * - mine: their own complaints as the complainant (open, closed).
 */
final readonly class ShowComplaintDashboard
{
    public function __construct(private ComplaintVisibility $visibility) {}

    /** @return array{handling: array{open: int, in_progress: int, overdue: int}, mine: array{open: int, closed: int}} */
    public function handle(User $user): array
    {
        $handled = fn () => $this->visibility->handledBy(Complaint::query(), $user);
        $mine = fn () => Complaint::query()->where('complainant_employee_id', $user->employee_id);

        return [
            'handling' => [
                'open' => $handled()->where('status', ComplaintStatus::Open)->count(),
                'in_progress' => $handled()->where('status', ComplaintStatus::InProgress)->count(),
                'overdue' => $handled()->where('status', '!=', ComplaintStatus::Closed)->where('due_at', '<', now())->count(),
            ],
            'mine' => [
                'open' => $user->employee_id === null ? 0 : $mine()->where('status', '!=', ComplaintStatus::Closed)->count(),
                'closed' => $user->employee_id === null ? 0 : $mine()->where('status', ComplaintStatus::Closed)->count(),
            ],
        ];
    }
}
