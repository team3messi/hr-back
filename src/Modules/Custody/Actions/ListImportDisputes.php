<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Custody\Enums\ImportDisputeStatus;
use Modules\Custody\Models\CustodyImportDispute;
use Modules\Custody\Services\ImportDisputeAccess;
use Modules\Identity\Models\User;

/** The disputes the viewer may see (scoped first), optionally by status; pending first, then newest. */
final readonly class ListImportDisputes
{
    public function __construct(private ImportDisputeAccess $access) {}

    /** @return LengthAwarePaginator<int, CustodyImportDispute> */
    public function handle(User $viewer, ?ImportDisputeStatus $status, int $perPage): LengthAwarePaginator
    {
        $query = $this->access->scope(CustodyImportDispute::query(), $viewer);

        if ($status !== null) {
            $query->where('status', $status);
        }

        return $query->with(ShowImportDispute::RELATIONS)
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($perPage);
    }
}
