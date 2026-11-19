<?php

declare(strict_types=1);

namespace Modules\Workflow\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Workflow\Models\ApprovalChain;

final class ListApprovalChains
{
    /** @return LengthAwarePaginator<int, ApprovalChain> */
    public function handle(int $perPage): LengthAwarePaginator
    {
        return ApprovalChain::query()->with('steps')->orderBy('request_type')->paginate($perPage);
    }
}
