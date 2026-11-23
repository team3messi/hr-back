<?php

declare(strict_types=1);

namespace Modules\Employees\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Modules\Employees\Enums\TerminationRequestStatus;
use Modules\Employees\Models\EmployeeTerminationRequest;
use Modules\Identity\Models\User;

/** V19: termination requests, newest first; never the viewer's own termination (it is about them). */
final class ListTerminationRequests
{
    /** @return LengthAwarePaginator<int, EmployeeTerminationRequest> */
    public function handle(User $viewer, ?TerminationRequestStatus $status, int $perPage): LengthAwarePaginator
    {
        return self::visibleTo($viewer)
            ->when($status !== null, fn ($q) => $q->where('status', $status))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    /**
     * The requests a viewer's list shows (B2-4: the show answers exactly these). The list's own authorization
     * (`TerminationRequestAccess::mayList`) runs first, in its Form Request.
     *
     * @return Builder<EmployeeTerminationRequest>
     */
    public static function visibleTo(User $viewer): Builder
    {
        return EmployeeTerminationRequest::query()
            ->with(['employee.user.roles', 'requestedBy'])
            ->when($viewer->employee_id !== null, fn ($q) => $q->where('employee_id', '!=', $viewer->employee_id));
    }
}
