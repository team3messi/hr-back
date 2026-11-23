<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Custody\Actions\CreateRoom;
use Modules\Custody\Actions\ListRooms;
use Modules\Custody\Actions\ShowRoomCustody;
use Modules\Custody\Actions\UpdateRoom;
use Modules\Custody\Http\Requests\ListRoomsRequest;
use Modules\Custody\Http\Requests\StoreRoomRequest;
use Modules\Custody\Http\Requests\UpdateRoomRequest;
use Modules\Custody\Http\Resources\RoomCustodyResource;
use Modules\Custody\Http\Resources\RoomResource;
use Modules\Custody\Models\Room;
use Modules\Custody\Services\RoomAccess;
use Modules\Identity\Models\User;

/**
 * Rooms (docs/ROOMS_PLAN.md R1, R2, R3, R8, R11): a place for department custody.
 *
 * @tags Custody
 */
final class RoomController
{
    /**
     * List rooms.
     *
     * R11: only the rooms you may open: HR and the storekeeper all; a department head its own department's rooms; a
     * room's responsible that room. Employees get an empty list. Scoped first, then the filters.
     */
    public function index(ListRoomsRequest $request, ListRooms $action): AnonymousResourceCollection
    {
        return RoomResource::collection($action->handle($request->viewer(), $request->filters(), $request->perPage()));
    }

    /**
     * Create a room.
     *
     * R1: HR (`inventory.manage`). A general room belongs to an HR department and needs a responsible (any active
     * employee); another room's optional responsible is an active employee of its department. Audited.
     */
    public function store(StoreRoomRequest $request, CreateRoom $action): JsonResponse
    {
        return (new RoomResource($action->handle($request->validated())->load(['department', 'responsible'])))->response()->setStatusCode(201);
    }

    /**
     * Show a room.
     *
     * R11: HR, the storekeeper, the head of the room's department, the room's responsible; anyone else 404.
     */
    public function show(Request $request, Room $room, RoomAccess $access): RoomResource
    {
        $access->ensureVisible($this->user($request), $room);

        return new RoomResource($room->load(['department', 'responsible']));
    }

    /**
     * Update a room.
     *
     * R1 / R2: HR any field (the department only while the room holds no open custody); the head of the room's
     * department ONLY `responsible_employee_id` of a non-general room (an active employee of the department; other keys
     * ignored). Not visible → 404; not allowed → 403. Audited.
     */
    public function update(UpdateRoomRequest $request, Room $room, UpdateRoom $action): RoomResource
    {
        return new RoomResource($action->handle($request->viewer(), $room, $request->validated())->load(['department', 'responsible']));
    }

    /**
     * A room's contents.
     *
     * R3 / R8: `lines` = the room's open department custody; `personal` = read-only, the open personal custody of the
     * employees whose room it is. Same visibility as the room (404 otherwise).
     */
    public function custody(Request $request, Room $room, RoomAccess $access, ShowRoomCustody $action): RoomCustodyResource
    {
        $access->ensureVisible($this->user($request), $room);

        return new RoomCustodyResource(['room' => $room->load(['department', 'responsible']), ...$action->handle($room)]);
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
