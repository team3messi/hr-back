<?php

declare(strict_types=1);

namespace Modules\Exports\Http\Controllers;

use App\Http\Controllers\Controller;
use Dedoc\Scramble\Attributes\Response as ResponseAttribute;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Modules\Exports\Actions\CreateExportDownloadLink;
use Modules\Exports\Actions\ExportRowsAsJson;
use Modules\Exports\Actions\ListExports;
use Modules\Exports\Actions\RequestExport;
use Modules\Exports\Actions\ServeExportFile;
use Modules\Exports\Actions\ShowExportCatalog;
use Modules\Exports\Enums\ExportFormat;
use Modules\Exports\Http\Requests\ListExportsRequest;
use Modules\Exports\Http\Requests\StoreExportRequest;
use Modules\Exports\Http\Resources\ExportResource;
use Modules\Exports\Models\Export;
use Modules\Identity\Models\User;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\GoneHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

final class ExportController extends Controller
{
    /**
     * The lists and reports the current user may export (drives the "Export" buttons). `store_workbook` (kind
     * `workbook`, xlsx only, no filters): the store's two-sheet import layout, for `store.import` holders only.
     *
     * @response array{data: list<array{key: string, kind: 'report'|'list'|'workbook', name: string, formats: list<'xlsx'|'pdf'|'json'>, required_filters: list<string>}>}
     */
    public function catalog(Request $request, ShowExportCatalog $action): JsonResponse
    {
        return response()->json(['data' => $action->handle($this->user($request))]);
    }

    /**
     * Request an export.
     *
     * `xlsx` / `pdf`: queued (202 `{id, status}`); download the file when it is done. `json` (V31, lists and reports
     * only): 200 with every row matching the filters at once, no pagination, in the xlsx export's columns and order,
     * values raw (escape cells starting with = + - @ TAB CR when you build a spreadsheet); more than
     * `hr.exports.json_max_rows` rows (default 10,000) → 422 on `filters` (narrow them). No export row or file for
     * json; one audit entry with the row count. The store workbook and the room inventory take xlsx only (json → 422).
     * 403 when the list is closed to you with these filters; 429 after 5 exports (any format) in 10 minutes.
     *
     * @throws AccessDeniedHttpException the list is closed to you with these filters
     * @throws TooManyRequestsHttpException more than 5 exports in 10 minutes (Q5c)
     * @throws NotFoundHttpException a filter names an employee (or another path record) outside your scope (A.18)
     */
    public function store(StoreExportRequest $request, RequestExport $action, ExportRowsAsJson $json): JsonResponse
    {
        if ($request->exportFormat() === ExportFormat::Json) {
            $result = $json->handle($this->user($request), $request->exportList(), $request->filters());

            /**
             * `json` (V31): every matching row at once; `columns` names each cell position (same order as every row),
             * labelled in the request's language.
             *
             * @status 200
             *
             * @body array{data: list<list<string|int|float|bool|null>>, columns: list<array{key: string, label: string}>}
             */
            return response()->json(['data' => $result['rows'], 'columns' => $result['columns']]);
        }

        $export = $action->handle($this->user($request), $request->exportList(), $request->exportFormat(), $request->filters());

        /**
         * `xlsx` / `pdf`: queued.
         *
         * @status 202
         *
         * @body array{data: array{id: string, status: string}}
         */
        return response()->json(['data' => ['id' => $export->id, 'status' => $export->status->value]], 202);
    }

    /** My exports, newest first. */
    public function index(ListExportsRequest $request, ListExports $action): AnonymousResourceCollection
    {
        return ExportResource::collection($action->handle($this->user($request), $request->perPage()));
    }

    /**
     * One of my exports (404 for anyone else's).
     */
    public function show(Request $request, string $export): ExportResource
    {
        return new ExportResource($this->mine($request, $export));
    }

    /**
     * A 5-minute signed link to the file. 409 while the export is not done (or expired).
     *
     * @throws ConflictHttpException not done yet, or expired
     *
     * @response array{data: array{url: string, expires_at: string}}
     */
    public function downloadLink(Request $request, string $export, CreateExportDownloadLink $action): JsonResponse
    {
        $user = $this->user($request);

        return response()->json(['data' => $action->handle($this->mine($request, $export), $user)]);
    }

    /**
     * The file (signed link). Another user's link, a lost permission or a deactivated requester → 403; expired → 410.
     *
     * @throws GoneHttpException the export expired (its file is deleted)
     */
    #[ResponseAttribute(200, 'The export file (xlsx)', mediaType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', type: 'string', format: 'binary')]
    #[ResponseAttribute(200, 'The export file (pdf)', mediaType: 'application/pdf', type: 'string', format: 'binary')]
    public function file(Request $request, string $export, ServeExportFile $action): Response
    {
        $model = Export::query()->find($export);

        if (! $model instanceof Export) {
            throw new NotFoundHttpException;
        }

        $by = $request->query('by');

        if (! is_string($by)) {
            throw new AccessDeniedHttpException;
        }

        return $action->handle($model, $by);
    }

    private function mine(Request $request, string $id): Export
    {
        $export = Export::query()->whereKey($id)->where('user_id', $this->user($request)->id)->first();

        if (! $export instanceof Export) {
            throw new NotFoundHttpException;
        }

        return $export;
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
