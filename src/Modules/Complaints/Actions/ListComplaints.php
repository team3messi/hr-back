<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Modules\Complaints\Contracts\ComplaintVisibility;
use Modules\Complaints\Enums\ComplaintAccessAction;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\ComplaintStatus;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Services\ComplaintAccessLogger;
use Modules\Identity\Models\User;

/**
 * Complaints the user may list, newest first, ALWAYS through ComplaintVisibility:
 *  - mine: the complaints the user filed (minus any where they are a party);
 *  - handling: the complaints the user currently handles;
 *  - all (default): both.
 * Disclosed outcomes are never listed (detail only).
 */
final readonly class ListComplaints
{
    public function __construct(
        private ComplaintVisibility $visibility,
        private ComplaintAccessLogger $log,
    ) {}

    /** @return LengthAwarePaginator<int, Complaint> */
    public function handle(User $user, string $scope, ?ComplaintStatus $status, ?ComplaintLevel $level, bool $overdueOnly, int $perPage): LengthAwarePaginator
    {
        $query = Complaint::query()->with(['complainant.department', 'handler']);

        $query = match ($scope) {
            'mine' => $user->employee_id === null
                ? $query->whereRaw('false')
                : $this->visibility->visibleTo($query, $user)->where('complainant_employee_id', $user->employee_id),
            'handling' => $this->visibility->handledBy($query, $user),
            default => $this->visibility->visibleTo($query, $user),
        };

        $page = $query
            ->when($status !== null, fn (Builder $q) => $q->where('status', $status?->value))
            ->when($level !== null, fn (Builder $q) => $q->where('level', $level?->value))
            ->when($overdueOnly, fn (Builder $q) => $q->where('status', '!=', ComplaintStatus::Closed->value)->where('due_at', '<=', now()))
            ->orderByDesc('submitted_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        // PDF §5 (Phase 9): every authorized access is logged, list rows included (one entry per complaint shown).
        foreach ($page->getCollection() as $complaint) {
            $this->log->record($complaint, $user, ComplaintAccessAction::Listed, ['scope' => $scope]);
        }

        return $page;
    }
}
