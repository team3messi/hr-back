<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions;

use Modules\Complaints\Contracts\ComplaintVisibility;
use Modules\Complaints\Enums\ComplaintAccessAction;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Services\ComplaintAccessLogger;
use Modules\Identity\Models\User;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Opens a complaint for the user (404 when not visible, never 403) and records the read in the complaint access log.
 * The resource then shows only what the viewer role allows.
 */
final readonly class ShowComplaint
{
    public function __construct(
        private ComplaintVisibility $visibility,
        private ComplaintAccessLogger $log,
    ) {}

    /** @return array{complaint: Complaint, role: ViewerRole} */
    public function handle(string $complaintId, User $user): array
    {
        $complaint = Complaint::query()->with(['parties.employee', 'parties.department', 'routingDepartment', 'complainant.department'])->find($complaintId);

        if ($complaint === null) {
            throw new NotFoundHttpException;
        }

        $role = $this->visibility->viewerRole($user, $complaint);

        if ($role === ViewerRole::None) {
            throw new NotFoundHttpException;
        }

        $this->log->record($complaint, $user, ComplaintAccessAction::Viewed, ['as' => $role->value]);

        if ($role === ViewerRole::Handler) {
            $complaint->load(['handler', 'levelChanges', 'relatedComplaint']);
        }

        return ['complaint' => $complaint, 'role' => $role];
    }
}
