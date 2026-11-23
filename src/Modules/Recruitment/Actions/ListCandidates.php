<?php

declare(strict_types=1);

namespace Modules\Recruitment\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Modules\Identity\Models\User;
use Modules\Recruitment\Enums\CandidateStage;
use Modules\Recruitment\Models\Candidate;
use Modules\Recruitment\Services\CandidateAccess;

/**
 * GET candidates: scoped FIRST (HR all; a head its exact departments, R1), then filtered (stage, department, search in
 * the name; HR also in phone / email). Newest first.
 */
final readonly class ListCandidates
{
    public function __construct(private CandidateAccess $access) {}

    /** @return LengthAwarePaginator<int, Candidate> */
    public function handle(User $user, ?string $search, ?CandidateStage $stage, ?string $departmentId, int $perPage): LengthAwarePaginator
    {
        $manages = $this->access->manages($user);
        $like = $search === null ? null : '%'.addcslashes($search, '%_\\').'%';

        return $this->access->scope(Candidate::query(), $user)
            ->with(['department', 'jobTitle'])
            ->when($stage !== null, fn (Builder $q) => $q->where('stage', $stage))
            ->when($departmentId !== null, fn (Builder $q) => $q->where('department_id', $departmentId))
            ->when($like !== null, fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('full_name', 'ilike', $like)
                ->when($manages, fn (Builder $q) => $q->orWhere('phone', 'ilike', $like)->orWhere('email', 'ilike', $like))))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($perPage);
    }
}
