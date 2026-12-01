<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Attendance\Actions\ImportAttendanceFile;
use Modules\Attendance\Actions\ListFingerprints;
use Modules\Attendance\Actions\ListImportBatches;
use Modules\Attendance\Actions\ShowImportBatch;
use Modules\Attendance\Http\Requests\ImportAttendanceFileRequest;
use Modules\Attendance\Http\Requests\ListImportBatchesRequest;
use Modules\Attendance\Http\Resources\AttendanceImportBatchResource;
use Modules\Identity\Models\User;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @tags Attendance imports
 */
final class AttendanceImportController
{
    /**
     * Import an attendance file.
     *
     * Requires `attendance.manage` (hr). multipart/form-data, max 5 MB: ZKTeco's attendance log export
     * (`attlog`: tab-separated user ID, `Y-m-d H:i:s`, other columns ignored) or a CSV with the header
     * `fingerprint_id,punched_at`. Times are Asia/Baghdad. Duplicates are ignored, unknown fingerprint IDs are stored unmatched (the answer lists them in `unmapped`), invalid lines (including punches more than 5 minutes in the future or older than 2 years) are counted and the first 20
     * are kept with their line numbers. Times: `Y-m-d H:i:s` or `Y-m-d H:i`.
     * 422 only when the whole file can't be read (empty, unknown format, CSV without the header).
     */
    public function store(ImportAttendanceFileRequest $request, ImportAttendanceFile $action, ListFingerprints $fingerprints): JsonResponse
    {
        $user = $request->user();

        $batch = $action->handle(
            $request->uploadedFile(),
            $request->importFormat(),
            $user instanceof User ? $user->id : null,
        );
        // The IDs of this file that still belong to nobody, for the linking screen shown right after the upload.
        $batch->setRelation('unmappedFingerprints', collect($fingerprints->handle(true, null, $batch->id)));

        return (new AttendanceImportBatchResource($batch))->response()->setStatusCode(201);
    }

    /**
     * List import batches.
     *
     * Requires `attendance.manage` (hr). Paginated, newest first.
     */
    public function index(ListImportBatchesRequest $request, ListImportBatches $action): AnonymousResourceCollection
    {
        return AttendanceImportBatchResource::collection($action->handle($request->perPage()));
    }

    /**
     * Show an import batch.
     *
     * Requires `attendance.manage` (hr). Invalid line details are only returned by the upload itself.
     *
     * @throws NotFoundHttpException
     */
    public function show(ListImportBatchesRequest $request, string $batch, ShowImportBatch $action): AttendanceImportBatchResource
    {
        return new AttendanceImportBatchResource($action->handle($batch));
    }
}
