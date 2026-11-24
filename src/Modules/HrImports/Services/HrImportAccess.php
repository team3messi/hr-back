<?php

declare(strict_types=1);

namespace Modules\HrImports\Services;

use Illuminate\Http\Exceptions\HttpResponseException;
use Modules\HrImports\Enums\HrImportStatus;
use Modules\HrImports\Models\HrImport;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The one way to reach an HR import from a request (M-1): anyone but its uploader, an unknown id and a swept import all
 * answer the same 404; so does an uploader who no longer holds hr_imports.manage. open() then refuses a preview past
 * its 30 minutes (409 import_expired) or not ready (409 import_not_ready / import_already_applied).
 */
final class HrImportAccess
{
    public function forUploader(User $user, string $id): HrImport
    {
        $import = $user->can(Permission::HrImportsManage->value) ? HrImport::query()
            ->whereKey($id)
            ->where('uploaded_by_user_id', $user->id)
            ->where('status', '!=', HrImportStatus::Expired)
            ->first() : null;

        if (! $import instanceof HrImport) {
            throw new NotFoundHttpException;
        }

        return $import;
    }

    /** The import may take choices / a confirm: a ready preview within its 30 minutes. */
    public function open(HrImport $import): void
    {
        if ($import->status === HrImportStatus::Applied) {
            throw self::conflict('import_already_applied');
        }

        if ($import->isExpired()) {
            throw self::conflict('import_expired');
        }

        if ($import->status !== HrImportStatus::PreviewReady) {
            throw self::conflict('import_not_ready');
        }
    }

    /** Re-checked when a queued job runs: an active, usable account that still holds hr_imports.manage. */
    public static function uploaderMay(User $uploader): bool
    {
        return $uploader->is_active && ! $uploader->must_change_password && $uploader->can(Permission::HrImportsManage->value);
    }

    private static function conflict(string $code): HttpResponseException
    {
        return new HttpResponseException(response()->json(['message' => __('hr_import.'.$code), 'code' => $code], 409));
    }
}
