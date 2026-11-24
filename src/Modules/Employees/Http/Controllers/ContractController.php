<?php

declare(strict_types=1);

namespace Modules\Employees\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Modules\Employees\Actions\CreateContract;
use Modules\Employees\Actions\CreateContractFileUrl;
use Modules\Employees\Actions\DeleteContract;
use Modules\Employees\Actions\ListContracts;
use Modules\Employees\Actions\UpdateContract;
use Modules\Employees\Enums\EmploymentType;
use Modules\Employees\Http\Requests\PaginationRequest;
use Modules\Employees\Http\Requests\StoreContractRequest;
use Modules\Employees\Http\Requests\UpdateContractRequest;
use Modules\Employees\Http\Resources\ContractResource;
use Modules\Employees\Models\Contract;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;

/**
 * @tags Contracts
 */
final class ContractController extends Controller
{
    /**
     * List an employee's contracts.
     *
     * Allowed for the employee themself and users with `contracts.view_all` (department managers have no
     * access). Paginated, newest first; deleted contracts are not listed.
     */
    public function index(PaginationRequest $request, Employee $employee, ListContracts $action): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', [Contract::class, $employee]);

        return ContractResource::collection($action->handle($employee, $request->perPage()));
    }

    /**
     * Add a contract.
     *
     * Requires `contracts.manage`. `type` is an employment type. `ends_on` is required for `fixed_term` and
     * `trainee`. Contracts of one employee may not overlap (an open-ended contract runs forever).
     * The optional signed `file` (PDF/JPG/PNG, max 10 MB) needs multipart/form-data. `salary` (F6, IQD) is shown
     * only to the employee and HR; never on one's own contract (H-04).
     */
    public function store(StoreContractRequest $request, Employee $employee, CreateContract $action): ContractResource
    {
        $endsOn = $request->filled('ends_on') ? $request->string('ends_on')->toString() : null;
        $notes = $request->filled('notes') ? $request->string('notes')->toString() : null;
        $salary = $request->filled('salary') ? $request->string('salary')->toString() : null;

        /** @status 201 */
        return new ContractResource($action->handle(
            $employee,
            EmploymentType::from($request->string('type')->toString()),
            $request->string('starts_on')->toString(),
            $endsOn,
            $notes,
            $this->uploadedFile($request),
            $salary,
        )->load(Contract::SUMMARY));
    }

    /**
     * Update a contract.
     *
     * Requires `contracts.manage`. Only the sent fields change; the rules (end date, no overlap) are checked
     * on the result. To replace the signed file send multipart/form-data as POST with `_method=PATCH`.
     */
    public function update(UpdateContractRequest $request, Contract $contract, UpdateContract $action): ContractResource
    {
        return new ContractResource($action->handle($contract, $request->safe()->except('file'), $this->uploadedFile($request))->load(Contract::SUMMARY));
    }

    /**
     * Delete a contract.
     *
     * Requires `contracts.manage`. Soft delete: the record and its file are kept and the deletion is logged.
     */
    public function destroy(Contract $contract, DeleteContract $action): Response
    {
        Gate::authorize('delete', $contract);

        $action->handle($contract);

        return response()->noContent();
    }

    /**
     * Get a link to the signed contract file.
     *
     * Same access as viewing the contract. Returns a signed URL valid for 5 minutes that needs no token.
     * The download itself is recorded in the audit log. 404 when the contract has no file.
     *
     * @response array{data: array{url: string, expires_at: string}}
     */
    public function file(Request $request, Contract $contract, CreateContractFileUrl $action): JsonResponse
    {
        // Unknown and forbidden answer the same (M-1).
        abort_unless(Gate::allows('view', $contract), 404);

        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return response()->json(['data' => $action->handle($contract, $user)]);
    }

    private function uploadedFile(Request $request): ?UploadedFile
    {
        $file = $request->file('file');

        return $file instanceof UploadedFile ? $file : null;
    }
}
