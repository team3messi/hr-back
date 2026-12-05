<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Custody\Actions\RegisterEmployeeCustody;
use Modules\Custody\Actions\RegisterRoomContents;
use Modules\Custody\Actions\ShowCustodyRecord;
use Modules\Custody\Actions\SplitCustody;
use Modules\Custody\Http\Requests\RegisterEmployeeCustodyRequest;
use Modules\Custody\Http\Requests\RegisterRoomContentsRequest;
use Modules\Custody\Http\Requests\SplitCustodyRequest;
use Modules\Custody\Http\Resources\CustodyRecordResource;
use Modules\Custody\Models\CustodyRecord;
use Modules\Custody\Models\Room;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Store\Http\Resources\HandoverResource;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * @tags Custody
 */
final class RoomCustodyController
{
    /**
     * Register a room's contents.
     *
     * HR (`inventory.manage`); a room the caller may not see → 404. A registration handover (R4-2): numbered
     * (HO-YYYY-NNNN, `kind` registration), NO stock movement, to the room's department, received by the room's
     * department head (who acknowledges it). One department custody record per line, in the room, with its condition,
     * serial and notes. A line names an `item_id` (active, returnable) or an `item_name` (an exact name; unknown → a new
     * returnable catalog item with zero stock, audited). 422 when the room's department has no active head, or the head is the caller.
     *
     * @status 201
     */
    public function register(RegisterRoomContentsRequest $request, Room $room, RegisterRoomContents $action): JsonResponse
    {
        $handover = $action->handle($room, $request->lines(), $this->user($request));

        return (new HandoverResource($handover->load(['lines.item', 'lines.unit', 'recipientEmployee', 'recipientDepartment', 'receivedBy'])))->response()->setStatusCode(201);
    }

    /**
     * Record an employee's existing custody (V54).
     *
     * HR (`inventory.manage`), from the employee's record. Custody the employee already holds (given before
     * the system, or outside a request): one numbered handover (`kind` registration), NO stock movement, to the
     * employee, dated `given_on` (default today) and received by the employee, who acknowledges it in the app. One
     * custody record per line with its condition, serial and notes; a line names an `item_id` (active, returnable)
     * or an `item_name` (exact name; unknown → a new returnable catalog item with zero stock). 422 for oneself, an
     * employee who is not active, or a date before the hire date.
     *
     * @status 201
     */
    public function registerForEmployee(RegisterEmployeeCustodyRequest $request, Employee $employee, RegisterEmployeeCustody $action): JsonResponse
    {
        $handover = $action->handle($employee, $request->lines(), $request->givenOn(), $this->user($request));

        return (new HandoverResource($handover->load(['lines.item', 'lines.unit', 'recipientEmployee', 'recipientDepartment', 'receivedBy'])))->response()->setStatusCode(201);
    }

    /**
     * Split custody by condition.
     *
     * HR (`inventory.manage`) or the storekeeper (`custody.manage`); a record the caller may not see → 404. R5:
     * `quantity` (more than 0, less than the record's) moves to a NEW record with `condition`, same item, department,
     * room and handover line; the record keeps the rest. Department custody only, whole (nothing returned or written
     * off), not a serial unit, and another condition than the record's (else 422). Audited. Returns the new record.
     *
     * @status 201
     */
    public function split(SplitCustodyRequest $request, CustodyRecord $custody, SplitCustody $action, ShowCustodyRecord $show): JsonResponse
    {
        $split = $action->handle($custody, $request->condition(), $request->quantity(), $this->user($request));

        return (new CustodyRecordResource($show->handle($split)))->response()->setStatusCode(201);
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new AccessDeniedHttpException;
        }

        return $user;
    }
}
