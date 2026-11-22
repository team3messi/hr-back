<?php

declare(strict_types=1);

namespace Modules\Employees\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Employees\Actions\ListAllContracts;
use Modules\Employees\Http\Requests\ListAllContractsRequest;
use Modules\Employees\Http\Resources\ContractResource;

/**
 * @tags Contracts
 */
final class AllContractsController extends Controller
{
    /**
     * List all contracts (F5).
     *
     * HR only (`contracts.view_all`): 403 for everyone else, department managers included. Filters: `status`
     * (active | upcoming | ended, relative to today), `ends_before` (Y-m-d, strictly before; open-ended contracts
     * excluded), `employment_type`. Default order: end date, soonest first, open-ended last. `salary` (F6) follows the
     * contract resource's rule; `sort=salary|-salary`, `salary_min`, `salary_max` are for salary viewers only (422
     * otherwise). Deleted contracts are not listed.
     */
    public function __invoke(ListAllContractsRequest $request, ListAllContracts $action): AnonymousResourceCollection
    {
        return ContractResource::collection($action->handle($request->filters(), $request->perPage()));
    }
}
