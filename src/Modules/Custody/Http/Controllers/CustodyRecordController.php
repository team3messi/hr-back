<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Controllers;

use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Modules\Custody\Actions\ListCustodyRecords;
use Modules\Custody\Actions\ListCustodyReturns;
use Modules\Custody\Actions\ShowCustodyRecord;
use Modules\Custody\Enums\ReturnCondition;
use Modules\Custody\Http\Requests\ListAllCustodyRequest;
use Modules\Custody\Http\Requests\ListReturnsRequest;
use Modules\Custody\Http\Resources\CustodyRecordResource;
use Modules\Custody\Http\Resources\CustodyReturnResource;
use Modules\Custody\Models\CustodyRecord;
use Modules\Custody\Policies\CustodyPolicy;

/** @tags Custody */
final class CustodyRecordController
{
    /**
     * List all custody records.
     *
     * `custody.view_all` (administration, hr, storekeeper). Filters: status (default all), holder_type, employee_id,
     * department_id, item_id. Newest first, with the holder and the open quantity.
     */
    public function index(ListAllCustodyRequest $request, ListCustodyRecords $action): AnonymousResourceCollection
    {
        return CustodyRecordResource::collection($action->handle($request->filters(), $request->integer('per_page', 50)));
    }

    /**
     * Show a custody record.
     *
     * With its handover record, returns, write-offs and inventory-count history. The holder, their managers (personal),
     * the department's managers or follow-up person (shared), `custody.view_all`.
     */
    public function show(CustodyRecord $custody, ShowCustodyRecord $action): CustodyRecordResource
    {
        // M-1 / A.18: hidden → 404, never a 403 that confirms it exists.
        abort_unless(Gate::allows(CustodyPolicy::VIEW_RECORD, [$custody]), 404);

        return new CustodyRecordResource($action->handle($custody));
    }

    /**
     * List custody returns.
     *
     * `custody.write_off` (administration) or `custody.view_all`. `status=pending_decision`: damaged returns waiting for
     * Administration's decision (oldest first); `decided`. Filters: condition, employee_id.
     */
    public function returns(ListReturnsRequest $request, ListCustodyReturns $action): AnonymousResourceCollection
    {
        return CustodyReturnResource::collection($action->handle(
            $request->statusFilter(),
            $request->enum('condition', ReturnCondition::class),
            $request->filled('employee_id') ? $request->string('employee_id')->toString() : null,
            $request->integer('per_page', 50),
        ));
    }
}
