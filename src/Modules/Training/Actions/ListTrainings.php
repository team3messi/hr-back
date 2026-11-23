<?php

declare(strict_types=1);

namespace Modules\Training\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Identity\Models\User;
use Modules\Training\Enums\TrainingStatus;
use Modules\Training\Models\Training;
use Modules\Training\Services\TrainingAccess;

/** GET trainings (T5): the viewer's scope FIRST, then the filters (they only narrow); newest first. */
final readonly class ListTrainings
{
    public function __construct(private TrainingAccess $access) {}

    /** @return LengthAwarePaginator<int, Training> */
    public function handle(User $viewer, ?TrainingStatus $status, ?string $employeeId, int $perPage): LengthAwarePaginator
    {
        return $this->access->scope(Training::query()->with('employee'), $viewer)
            ->when($status !== null, fn ($q) => $q->where('status', $status))
            ->when($employeeId, fn ($q, string $id) => $q->where('employee_id', strtolower($id)))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($perPage);
    }
}
