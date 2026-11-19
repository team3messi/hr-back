<?php

declare(strict_types=1);

namespace Modules\Shared\Http\Controllers;

use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Pagination\LengthAwarePaginator;
use Modules\Shared\Actions\ListAuditLogs;
use Modules\Shared\Http\Requests\ListAuditLogsRequest;
use Modules\Shared\Http\Resources\AuditLogResource;

/**
 * @tags Audit log
 */
final class AuditLogController
{
    /**
     * List audit entries.
     *
     * `audit.view` only (system admin, administration). Newest first. Entries can never be changed or deleted.
     *
     * @return AnonymousResourceCollection<LengthAwarePaginator<int, AuditLogResource>>
     */
    public function index(ListAuditLogsRequest $request, ListAuditLogs $listAuditLogs): AnonymousResourceCollection
    {
        return AuditLogResource::collection($listAuditLogs->handle($request->filters(), $request->perPage()));
    }
}
