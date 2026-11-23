<?php

declare(strict_types=1);

namespace Modules\Store\Services\Import;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Gate;
use Modules\Identity\Models\User;
use Modules\Store\Enums\StoreImportStatus;
use Modules\Store\Models\StoreImport;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The one way to reach an import from a request (M-1, §3 step 4): anyone but its uploader, an unknown id and a swept
 * (expired) import all answer the same 404; the uploader without store.import any more 403; open() then refuses a
 * preview that is past its 30 minutes (409 import_expired) or not ready (409 import_not_ready).
 */
final class StoreImportAccess
{
    public function forUploader(User $user, string $id): StoreImport
    {
        $import = StoreImport::query()
            ->whereKey($id)
            ->where('uploaded_by_user_id', $user->id)
            ->where('status', '!=', StoreImportStatus::Expired)
            ->first();

        if (! $import instanceof StoreImport) {
            throw new NotFoundHttpException;
        }

        if (Gate::forUser($user)->denies('view', $import)) {
            throw new AccessDeniedHttpException;
        }

        return $import;
    }

    /** The import may take choices / a confirm: a ready preview within its 30 minutes. */
    public function open(StoreImport $import): void
    {
        if ($import->isExpired()) {
            throw self::conflict('import_expired');
        }

        if ($import->status !== StoreImportStatus::PreviewReady) {
            throw self::conflict('import_not_ready');
        }
    }

    private static function conflict(string $code): HttpResponseException
    {
        return new HttpResponseException(response()->json(['message' => __('store_import.'.$code), 'code' => $code], 409));
    }
}
