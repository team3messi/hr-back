<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Modules\Custody\Actions\ImportInventoryCountFile;
use Modules\Custody\Actions\ListInventoryCounts;
use Modules\Custody\Actions\OpenInventoryCount;
use Modules\Custody\Actions\SaveCountSchedule;
use Modules\Custody\Actions\SaveInventoryCountLines;
use Modules\Custody\Actions\SubmitInventoryCount;
use Modules\Custody\Http\Requests\CountActionRequest;
use Modules\Custody\Http\Requests\ListCountsRequest;
use Modules\Custody\Http\Requests\OpenInventoryCountRequest;
use Modules\Custody\Http\Requests\SaveCountScheduleRequest;
use Modules\Custody\Http\Resources\CountScheduleResource;
use Modules\Custody\Http\Resources\InventoryCountImportResource;
use Modules\Custody\Http\Resources\InventoryCountResource;
use Modules\Custody\Models\InventoryCount;
use Modules\Custody\Models\InventoryCountFile;
use Modules\Custody\Models\InventoryCountSchedule;
use Modules\Custody\Policies\CustodyPolicy;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/**
 * Inventory counts of shared custody (K7): Administration's schedules; counts opened by the daily job, filled and
 * submitted by the department's follow-up person (or its manager) within 3 working days. V38: a submitted count is
 * final (completed); there is no review step.
 *
 * @tags Custody: inventory counts
 */
final class InventoryCountController
{
    private const array WITH = ['department', 'room', 'signedBy', 'lines.record.item', 'files'];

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
     * Fill an open count from a file (V49, `inventory.conduct`): `file` is an Excel (.xlsx), Word (.docx) or PDF file (up
     * to 10 MB; read by content). Its table needs an item column (اسم المادة / الغرض ...) and a quantity column (العدد /
     * الكمية), optionally condition and notes. Each row fills the line of the same item; the file is kept with the count.
     * `meta.import` lists the rows that matched nothing, the warnings and the lines the file did not mention. The count
     * stays open: review, then submit as usual. `422` when the count is closed, the file cannot be read (a scanned PDF
     * has no text) or no row matched.
     *
     * @response array{data: InventoryCountImportResource, meta: array{import: array{file: array{id: string, name: string, format: 'xlsx'|'docx'|'pdf'}, rows_read: int, rows_matched: int, unmatched: list<array{row: int, item: string, reason: string, message: string}>, warnings: list<array{row: int, item: string, reason: string, message: string}>, not_in_file: list<string>}}}
     */
    public function import(CountActionRequest $request, InventoryCount $count, ImportInventoryCountFile $action): InventoryCountImportResource
    {
        $result = $action->handle($count, $this->user($request), $request->sheet());

        return new InventoryCountImportResource($result['count'], $result['report']);
    }

    /** Download the file a count was filled from (whoever may see the count; a room count the viewer may not see: 404). */
    public function file(Request $request, InventoryCount $count, InventoryCountFile $file): StreamedResponse
    {
        abort_unless($file->inventory_count_id === $count->id, 404);

        if ($count->room_id !== null && ! Gate::allows(CustodyPolicy::VIEW_COUNT, [$count])) {
            throw new NotFoundHttpException;
        }

        Gate::authorize(CustodyPolicy::VIEW_COUNT, [$count]);

        return Storage::disk('local')->download($file->file_path, $file->file_name);
    }

    /**
     * Submit a count (every line counted): V38, it is final (`completed`); nothing is applied to custody or stock. R6: a room count is signed by the room's responsible only, who
     * re-enters their password (`password`; a wrong one → 422, nothing signed); differences are sent to HR.
     *
     * @throws TooManyRequestsHttpException 5 wrong passwords in a minute
     */
    public function submit(CountActionRequest $request, InventoryCount $count, SubmitInventoryCount $action): InventoryCountResource
    {
        return new InventoryCountResource($action->handle($count, $this->user($request), $request->notes(), $request->password())->load(self::WITH));
    }

    /**
     * Removed (V38): a submitted count is final, there is no review. Always 410 Gone, whatever the id.
     *
     * @deprecated V38: answers 410 Gone
     */
    public function review(): JsonResponse
    {
        /**
         * @status 410
         *
         * @body array{message: string}
         */
        return response()->json(['message' => __('custody.count_review_removed')], 410);
    }

    /**
     * Open a count now (V38, `inventory.conduct`): `room_id` (an active room, even empty) or `department_id` (its
     * room-less shared custody; none → 422). Due today, no schedule; a room count's lines start as the room's record.
     * One open count per room / per department's room-less custody: another one → 409 `count_already_open`.
     *
     * @throws ConflictHttpException
     */
    public function store(OpenInventoryCountRequest $request, OpenInventoryCount $action): InventoryCountResource
    {
        /** @status 201 */
        return new InventoryCountResource($action->handle($request->roomId(), $request->departmentId())->load(self::WITH));
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User, 401);

        return $user;
    }
}
