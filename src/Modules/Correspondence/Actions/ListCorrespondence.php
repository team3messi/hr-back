<?php

declare(strict_types=1);

namespace Modules\Correspondence\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Modules\Correspondence\Enums\CorrespondenceDirection;
use Modules\Correspondence\Enums\CorrespondenceStatus;
use Modules\Correspondence\Models\Correspondence;
use Modules\Correspondence\Services\CorrespondenceAccess;
use Modules\Identity\Models\User;

/** The register: the letters the viewer may see (scoped FIRST, C4 included), then the filters; newest first. */
final readonly class ListCorrespondence
{
    public function __construct(private CorrespondenceAccess $access) {}

    /**
     * @param  array{direction: ?CorrespondenceDirection, status: ?CorrespondenceStatus, assigned_to_me: bool, q: ?string, year: ?int, overdue: bool}  $filters
     * @return LengthAwarePaginator<int, Correspondence>
     */
    public function handle(User $viewer, array $filters, int $perPage): LengthAwarePaginator
    {
        $query = $this->access->scope(Correspondence::query(), $viewer);

        if ($filters['direction'] !== null) {
            $query->where('direction', $filters['direction']);
        }

        if ($filters['status'] !== null) {
            $query->where('status', $filters['status']);
        }

        if ($filters['assigned_to_me']) {
            $query->whereExists(fn ($a) => $a->selectRaw('1')->from('correspondence_assignees')
                ->whereColumn('correspondence_assignees.correspondence_id', 'correspondence.id')
                ->where('correspondence_assignees.user_id', $viewer->id)->whereNull('correspondence_assignees.removed_at'));
        }

        if ($filters['year'] !== null) {
            $query->where('year', $filters['year']);
        }

        if ($filters['overdue']) {
            $query->whereNotNull('due_on')->where('due_on', '<', now()->toDateString())->where('status', '!=', CorrespondenceStatus::Closed);
        }

        if ($filters['q'] !== null && $filters['q'] !== '') {
            $like = '%'.addcslashes($filters['q'], '\\%_').'%';
            $query->where(fn (Builder $q) => $q->where('number', 'ilike', $like)->orWhere('subject', 'ilike', $like)
                ->orWhere('counterparty', 'ilike', $like)->orWhere('external_reference', 'ilike', $like)->orWhere('summary', 'ilike', $like));
        }

        return $query->with(['createdBy.employee', 'activeAssignees.user.employee', 'inReplyTo'])
            ->orderByDesc('registered_on')->orderByDesc('number')->orderBy('id')
            ->paginate($perPage);
    }
}
