<?php

declare(strict_types=1);

namespace Modules\Store\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Store\Actions\ApplyStoreImport;
use Modules\Store\Enums\StoreImportStatus;
use Modules\Store\Http\Resources\StoreImportResource;
use Modules\Store\Services\Import\StoreImportAccess;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @tags Store: imports
 */
final class StoreImportConfirmController
{
    /**
     * Confirm (apply) an import.
     *
     * The uploader only (`store.import`); anyone else, an unknown or a pruned import → 404. An expired preview (30
     * minutes after it was ready) → 409 `{code: import_expired}`; already applied → 409 `{code: import_already_applied}`;
     * not ready → 409 `{code: import_not_ready}`.
     *
     * Re-validates every row against the current data with the uploader's choices, then applies ALL OR NOTHING: any
     * error row, a row still needing a choice, or stock changed since the preview → 422 (errors keyed `<sheet>.<row>`)
     * and nothing is written (the preview rows show the new statuses). Applied: new categories and items with their
     * opening balance, update_details on existing items (descriptive fields only), then the handovers oldest first,
     * dated on the file and acknowledged on paper (custody for returnable items; consumables lower stock only). Each
     * recipient gets one `custody_import_summary` notification (department custody → the department head). The file
     * is deleted; the apply is audited with its counts.
     *
     * 200 with the applied import; 202 (`processing`) when the import has more than 1,000 rows: it is applied by a
     * queued job and the uploader is notified (`store_import_applied`).
     *
     * @throws NotFoundHttpException
     * @throws ConflictHttpException
     * @throws ValidationException
     */
    public function __invoke(Request $request, string $import, StoreImportAccess $access, ApplyStoreImport $action): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new AccessDeniedHttpException;
        }

        $model = $access->forUploader($user, $import);

        if ($model->status !== StoreImportStatus::Applied) {
            $access->open($model); // 409 import_expired / import_not_ready
        }

        $applied = $action->confirm($model, $user);

        // 200 applied now; 202 when a large file is applied by a queued job (two returns so the OpenAPI lists both).
        if (! $applied) {
            /** @status 202 */
            return (new StoreImportResource($model->refresh()))->response()->setStatusCode(202);
        }

        /** @status 200 */
        return (new StoreImportResource($model->refresh()))->response()->setStatusCode(200);
    }
}
