<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Modules\Custody\Actions\ListInventoryCounts;
use Modules\Custody\Actions\ReviewInventoryCount;
use Modules\Custody\Actions\SaveCountSchedule;
use Modules\Custody\Actions\SaveInventoryCountLines;
use Modules\Custody\Actions\SubmitInventoryCount;
use Modules\Custody\Http\Requests\CountActionRequest;
use Modules\Custody\Http\Requests\ListCountsRequest;
use Modules\Custody\Http\Requests\SaveCountScheduleRequest;
use Modules\Custody\Http\Resources\CountScheduleResource;
use Modules\Custody\Http\Resources\InventoryCountResource;
use Modules\Custody\Models\InventoryCount;
use Modules\Custody\Models\InventoryCountSchedule;
use Modules\Custody\Policies\CustodyPolicy;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/**
 * Inventory counts of shared custody (K7): Administration's schedules; counts opened by the daily job, filled and
 * submitted by the department's follow-up person (or its manager) within 3 working days, reviewed by Administration.
 *
 * @tags Custody: inventory counts
 */
final class InventoryCountController
{
    private const array WITH = ['department', 'room', 'signedBy', 'lines.record.item'];

    /** List count schedules (`inventory.manage`). */
    public function schedules(Request $request): AnonymousResourceCollection
    {
        abort_unless($request->user()?->can(Permission::InventoryManage->value) ?? false, 403);

        return CountScheduleResource::collection(InventoryCountSchedule::query()->orderBy('next_due_on')->paginate(50));
    }

    /** Create a count schedule (`inventory.manage`). */
    public function storeSchedule(SaveCountScheduleRequest $request, SaveCountSchedule $action): CountScheduleResource
    {
        /** @status 201 */
        return new CountScheduleResource($action->handle(null, $request->attributesToSave()));
    }

    /** Update a count schedule (`inventory.manage`). */
    public function updateSchedule(SaveCountScheduleRequest $request, InventoryCountSchedule $schedule, SaveCountSchedule $action): CountScheduleResource
    {
        return new CountScheduleResource($action->handle($schedule, $request->attributesToSave()));
    }

    /** List counts: all for `inventory.manage` / `custody.view_all`; else departments I manage or follow. */
    public function index(ListCountsRequest $request, ListInventoryCounts $action): AnonymousResourceCollection
    {
        return InventoryCountResource::collection($action->handle($this->user($request), $request->status(), $request->departmentId(), $request->perPage()));
    }

    /** Show a count with its lines. A room count is seen by the room's viewers only (R11): anyone else gets 404. */
    public function show(Request $request, InventoryCount $count): InventoryCountResource
    {
        if ($count->room_id !== null && ! Gate::allows(CustodyPolicy::VIEW_COUNT, [$count])) {
            throw new NotFoundHttpException;
        }

        Gate::authorize(CustodyPolicy::VIEW_COUNT, [$count]);

        return new InventoryCountResource($count->load(self::WITH));
    }

    /** Fill in counted quantities (the follow-up person or the department's managers), while open. */
    public function saveLines(CountActionRequest $request, InventoryCount $count, SaveInventoryCountLines $action): InventoryCountResource
    {
        return new InventoryCountResource($action->handle($count, $request->lines())->load(self::WITH));
    }

    /**
     * Submit a count for review (every line counted). R6: a room count is signed by the room's responsible only, who
     * re-enters their password (`password`; a wrong one → 422, nothing signed); differences are sent to HR.
     *
     * @throws TooManyRequestsHttpException 5 wrong passwords in a minute
     */
    public function submit(CountActionRequest $request, InventoryCount $count, SubmitInventoryCount $action): InventoryCountResource
    {
        return new InventoryCountResource($action->handle($count, $this->user($request), $request->notes(), $request->password())->load(self::WITH));
    }

    /**
     * Review a submitted count (`inventory.manage`; never whoever counted or signed). Quantity discrepancies are resolved
     * with write-offs / returns / registrations; a room count's condition differences are applied (split when needed).
     */
    public function review(CountActionRequest $request, InventoryCount $count, ReviewInventoryCount $action): InventoryCountResource
    {
        return new InventoryCountResource($action->handle($count, $this->user($request), $request->notes())->load(self::WITH));
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User, 401);

        return $user;
    }
}
