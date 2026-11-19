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
 * Authorization BEFORE validation for complaint actions: an unknown or invisible complaint is a 404 (never 403, so
 * nobody learns that it exists); a visible complaint with the wrong viewer role is a 403.
 *
 * @mixin FormRequest
 */
trait ResolvesComplaint
{
    private ?Complaint $resolvedComplaint = null;

    public function complaint(): Complaint
    {
        if ($this->resolvedComplaint instanceof Complaint) {
            return $this->resolvedComplaint;
        }

        $id = $this->route('complaint');
        $complaint = is_string($id) ? Complaint::query()->with(['parties.department', 'routingDepartment', 'complainant'])->find($id) : null;

        if ($complaint === null) {
            throw new NotFoundHttpException;
        }

        return $this->resolvedComplaint = $complaint;
    }

    protected function allowsComplaintRole(ViewerRole ...$allowed): bool
    {
        $user = $this->user();

        if (! $user instanceof User) {
            return false;
        }

        $role = app(ComplaintVisibility::class)->viewerRole($user, $this->complaint());

        if ($role === ViewerRole::None) {
            throw new NotFoundHttpException;
        }

        return in_array($role, $allowed, true);
    }
}
