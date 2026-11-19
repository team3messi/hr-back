<?php

declare(strict_types=1);

namespace Modules\Complaints\Services;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Models\Complaint;
use Modules\Identity\Models\User;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Re-reads a complaint under a row lock (inside the caller's transaction) and checks who may act on it. */
final readonly class ComplaintLock
{
    public function __construct(private ComplaintVisibilityService $visibility) {}

    public function lock(Complaint $complaint): Complaint
    {
        return Complaint::query()
            ->with(['parties.department', 'routingDepartment', 'complainant'])
            ->lockForUpdate()
            ->findOrFail($complaint->id);
    }

    /**
     * The viewer role of $user on the locked complaint: not visible → 404 (never 403: no existence leak);
     * visible but not one of $allowed → 403.
     */
    public function require(User $user, Complaint $complaint, ViewerRole ...$allowed): ViewerRole
    {
        $role = $this->visibility->viewerRole($user, $complaint);

        if ($role === ViewerRole::None) {
            throw new NotFoundHttpException;
        }

        if (! in_array($role, $allowed, true)) {
            throw new AuthorizationException(__('complaints.not_allowed'));
        }

        return $role;
    }

    public function requireOpen(Complaint $complaint): void
    {
        if ($complaint->isClosed()) {
            throw ValidationException::withMessages(['complaint' => __('complaints.closed')]);
        }
    }
}
