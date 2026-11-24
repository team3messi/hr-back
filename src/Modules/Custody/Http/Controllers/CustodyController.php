<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Controllers;

use Dedoc\Scramble\Attributes\Response as ResponseAttribute;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Modules\Custody\Actions\AppointCustodyFollower;
use Modules\Custody\Actions\DecideDamagedReturn;
use Modules\Custody\Actions\GetTerminationChecks;
use Modules\Custody\Actions\ListHolderCustody;
use Modules\Custody\Actions\ReturnCustody;
use Modules\Custody\Actions\TransferCustody;
use Modules\Custody\Actions\WriteOffCustody;
use Modules\Custody\Enums\HolderType;
use Modules\Custody\Http\Requests\AppointFollowerRequest;
use Modules\Custody\Http\Requests\CustodyListRequest;
use Modules\Custody\Http\Requests\DecideReturnRequest;
use Modules\Custody\Http\Requests\ReturnCustodyRequest;
use Modules\Custody\Http\Requests\TransferCustodyRequest;
use Modules\Custody\Http\Requests\WriteOffCustodyRequest;
use Modules\Custody\Http\Resources\CustodyRecordResource;
use Modules\Custody\Http\Resources\CustodyReturnResource;
use Modules\Custody\Http\Resources\FollowerResource;
use Modules\Custody\Models\CustodyRecord;
use Modules\Custody\Models\CustodyReturn;
use Modules\Custody\Policies\CustodyPolicy;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;

/**
 * Custody (ST3/ST4, K2–K10): personal and shared custody, returns, damaged-return decisions, write-offs, transfers,
 * follow-up persons and the termination check.
 *
 * @tags Custody
 */
final class CustodyController
{
    /**
     * An employee's personal custody.
     *
     * Open by default (`status=all` for history). The employee, their managers, `custody.view_all`.
     */
    public function employee(CustodyListRequest $request, Employee $employee, ListHolderCustody $action): AnonymousResourceCollection
    {
        return CustodyRecordResource::collection($action->handle(HolderType::Employee, $employee->id, $request->status(), $request->perPage()));
    }

    /**
     * A department's shared custody.
     *
     * Its managers (subtree), its follow-up person, `custody.view_all`.
     */
    public function department(CustodyListRequest $request, Department $department, ListHolderCustody $action): AnonymousResourceCollection
    {
        return CustodyRecordResource::collection($action->handle(HolderType::Department, $department->id, $request->status(), $request->perPage()));
    }

    /**
     * Record a return.
     *
     * Storekeeper (`custody.manage`). good → back to stock; damaged → not to stock, Administration decides. Part of a
     * quantity may be returned; the record closes when nothing is held any more.
     */
    public function return(ReturnCustodyRequest $request, CustodyRecord $custody, ReturnCustody $action): JsonResponse
    {
        $return = $action->handle($custody, $this->user($request), $request->quantity(), $request->condition(), $request->notes());

        return (new CustodyReturnResource($return))->response()->setStatusCode(201);
    }

    /**
     * Decide a damaged return.
     *
     * Administration (`custody.write_off`), once: repaired → back to stock; written_off → written off.
     */
    public function decide(DecideReturnRequest $request, CustodyReturn $return, DecideDamagedReturn $action): CustodyReturnResource
    {
        return new CustodyReturnResource($action->handle($return, $request->decision(), $this->user($request), $request->reason()));
    }

    /**
     * Write off custody.
     *
     * Administration (`custody.write_off`), reason required (e.g. lost). No stock movement, no financial charge.
     */
    public function writeOff(WriteOffCustodyRequest $request, CustodyRecord $custody, WriteOffCustody $action): JsonResponse
    {
        $writeOff = $action->handle($custody, $this->user($request), $request->quantity(), $request->reason());

        /**
         * @status 201
         *
         * @body array{data: array{id: string, custody_record_id: string, quantity: string, reason: string}}
         */
        return new JsonResponse(['data' => [
            'id' => $writeOff->id,
            'custody_record_id' => $writeOff->custody_record_id,
            'quantity' => $writeOff->quantity,
            'reason' => $writeOff->reason,
        ]], 201);
    }

    /**
     * Transfer custody.
     *
     * Storekeeper (`custody.manage`): to another employee or department, with a new numbered handover record that the
     * new holder acknowledges (K8). Returns the new handover id and number. `room_id` (R9) places department custody in
     * an active room of the new holder department; `room_id` alone moves department custody to another room of its own
     * department (any other room → 422 `room_id`).
     */
    public function transfer(TransferCustodyRequest $request, CustodyRecord $custody, TransferCustody $action): JsonResponse
    {
        $handover = $action->handle($custody, $request->toType(), $request->toId(), $request->receivedBy(), $this->user($request), $request->notes(), $request->roomId());

        /**
         * @status 201
         *
         * @body array{data: array{handover_id: string, number: string}}
         */
        return response()->json(['data' => ['handover_id' => $handover->id, 'number' => $handover->number]], 201);
    }

    /**
     * Appoint the department's custody follow-up person.
     *
     * The department manager (subtree) or `inventory.manage`: an active employee of the department (K7). 201 when the
     * department had no follow-up person yet, 200 when it replaces one.
     */
    #[ResponseAttribute(201, 'A first follow-up person appointed', type: 'array{data: array{department_id: string, employee?: array{id: string, name: string}, appointed_by_user_id: string|null, appointed_at: string}}')]
    public function appointFollower(AppointFollowerRequest $request, Department $department, AppointCustodyFollower $action): FollowerResource
    {
        return new FollowerResource($action->handle($department, $request->employee(), $this->user($request)));
    }

    /**
     * Termination check: open custody.
     *
     * The employee's open personal custody, shown before confirming a termination (a warning, not a block; K9).
     * `employees.manage` (hr) or `custody.view_all`.
     *
     * @response array{data: array{open_custody_count: int, records: list<\Modules\Custody\Http\Resources\CustodyRecordResource>}}
     */
    public function terminationChecks(Request $request, Employee $employee, GetTerminationChecks $action): JsonResponse
    {
        Gate::authorize(CustodyPolicy::TERMINATION_CHECKS);

        $records = $action->handle($employee);

        return response()->json(['data' => [
            'open_custody_count' => $records->count(),
            'records' => CustodyRecordResource::collection($records)->resolve($request),
        ]]);
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User, 401);

        return $user;
    }
}
