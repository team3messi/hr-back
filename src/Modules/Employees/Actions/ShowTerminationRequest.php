<?php

declare(strict_types=1);

namespace Modules\Employees\Actions;

use Modules\Employees\Models\EmployeeTerminationRequest;
use Modules\Employees\Policies\TerminationRequestAccess;
use Modules\Identity\Models\User;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * B2-4: one termination request, exactly as the viewer's list shows it. A request outside the viewer's list (or a
 * viewer who has no list) answers the same 404 as an unknown id (M-1: no existence oracle).
 */
final class ShowTerminationRequest
{
    public function handle(User $viewer, string $id): EmployeeTerminationRequest
    {
        $termination = TerminationRequestAccess::mayList($viewer)
            ? ListTerminationRequests::visibleTo($viewer)->whereKey($id)->first()
            : null;

        if (! $termination instanceof EmployeeTerminationRequest) {
            throw new NotFoundHttpException;
        }

        return $termination;
    }
}
