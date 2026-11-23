<?php

declare(strict_types=1);

namespace Modules\Store\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Identity\Models\User;
use Modules\Store\Actions\SaveStoreImportChoices;
use Modules\Store\Actions\StartStoreImport;
use Modules\Store\Http\Requests\ShowStoreImportRequest;
use Modules\Store\Http\Requests\StoreImportChoicesRequest;
use Modules\Store\Http\Requests\StoreImportUploadRequest;
use Modules\Store\Http\Resources\StoreImportResource;
use Modules\Store\Models\StoreImport;
use Modules\Store\Services\Import\StoreImportAccess;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** The store-workbook import (docs/STORE_IMPORT_PLAN.md §3): upload, preview, choices. The confirm is StoreImportConfirmController. */
final class StoreImportController extends Controller
{
    /** Upload a workbook (202; a small file is preview_ready at once, a large one is processed in the background). */
    public function store(StoreImportUploadRequest $request, StartStoreImport $action): JsonResponse
    {
        $import = $action->handle($this->user($request), $request->workbook(), $request->boolean('update_details'), $request->template());

        return (new StoreImportResource($import))->response()->setStatusCode(202);
    }

    /** The import and its per-row preview (uploader only; 404 for anyone else). */
    public function show(ShowStoreImportRequest $request, string $import, StoreImportAccess $access): StoreImportResource
    {
        return new StoreImportResource($this->withRows($access->forUploader($this->user($request), $import)));
    }

    /** Save choices for flagged rows; the preview is re-validated (409 import_expired after 30 minutes). */
    public function choices(StoreImportChoicesRequest $request, string $import, StoreImportAccess $access, SaveStoreImportChoices $action): StoreImportResource
    {
        $user = $this->user($request);
        $model = $action->handle($access->forUploader($user, $import), $user, $request->choices());

        return new StoreImportResource($this->withRows($model));
    }

    private function withRows(StoreImport $import): StoreImport
    {
        return $import->load(['rows' => fn ($q) => $q->orderBy('sheet')->orderBy('row')]);
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : throw new AccessDeniedHttpException;
    }
}
