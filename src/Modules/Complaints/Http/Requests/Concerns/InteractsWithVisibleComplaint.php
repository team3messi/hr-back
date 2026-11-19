<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Requests\Concerns;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Complaints\Contracts\ComplaintVisibility;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Models\Complaint;
use Modules\Identity\Models\User;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * For the complaint interaction requests (messages, attachments, access log): resolves {complaint} and the
 * viewer's role in authorize(), BEFORE validation. A complaint the user may not use on this surface answers 404,
 * never 403, so nobody can learn that it exists (plan §2).
 *
 * @mixin FormRequest
 */
trait InteractsWithVisibleComplaint
{
    private ?Complaint $resolvedComplaint = null;

    private ?ViewerRole $resolvedViewerRole = null;

    public function complaint(): Complaint
    {
        if ($this->resolvedComplaint === null) {
            throw new NotFoundHttpException;
        }

        return $this->resolvedComplaint;
    }

    public function viewerRole(): ViewerRole
    {
        return $this->resolvedViewerRole ?? ViewerRole::None;
    }

    public function viewer(): User
    {
        $user = $this->user();

        if (! $user instanceof User) {
            throw new NotFoundHttpException;
        }

        return $user;
    }

    /**
     * Loads the complaint and checks that the viewer has one of $roles on it; otherwise 404.
     *
     * @param  list<ViewerRole>  $roles
     */
    protected function authorizeComplaintRoles(array $roles): bool
    {
        $id = $this->route('complaint');
        $complaint = is_string($id) ? Complaint::query()->find($id) : null;

        if (! $complaint instanceof Complaint) {
            throw new NotFoundHttpException;
        }

        $role = app(ComplaintVisibility::class)->viewerRole($this->viewer(), $complaint);

        if (! in_array($role, $roles, true)) {
            throw new NotFoundHttpException;
        }

        $this->resolvedComplaint = $complaint;
        $this->resolvedViewerRole = $role;

        return true;
    }
}
