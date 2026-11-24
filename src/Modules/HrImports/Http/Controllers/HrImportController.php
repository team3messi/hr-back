<?php

declare(strict_types=1);

namespace Modules\HrImports\Http\Controllers;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Modules\HrImports\Actions\ApplyHrImport;
use Modules\HrImports\Actions\SaveHrImportChoices;
use Modules\HrImports\Actions\StartHrImport;
use Modules\HrImports\Http\Requests\HrImportChoicesRequest;
use Modules\HrImports\Http\Requests\HrImportTemplateRequest;
use Modules\HrImports\Http\Requests\HrImportUploadRequest;
use Modules\HrImports\Http\Resources\HrImportResource;
use Modules\HrImports\Http\TemplateDownload;
use Modules\HrImports\Services\HrImportAccess;
use Modules\HrImports\Services\HrImportTemplate;
use Modules\Identity\Models\User;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * @tags HR imports
 */
final class HrImportController
{
    /**
     * Download a blank import workbook.
     *
     * `hr_imports.manage` (HR). One sheet named after the kind (الموظفون, الأرصدة الافتتاحية, العقود) with its header
     * row; an .xlsx, not stored, `Cache-Control: no-store`.
     *
     * @response 200 string
     */
    public function template(HrImportTemplateRequest $request, HrImportTemplate $templates): BinaryFileResponse
    {
        $path = tempnam(sys_get_temp_dir(), 'hrtpl').'.xlsx';
        $name = $templates->write($request->kind(), $path);

        $response = new TemplateDownload($path, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);

        return $response->setContentDisposition('attachment', $name)->deleteFileAfterSend();
    }

    /**
     * Upload an HR import workbook.
     *
     * `hr_imports.manage` (HR; sensitive). An .xlsx checked by content, within the store import's limits (settings
     * `store_import_max_mb`, `store_import_max_rows`); cell VALUES only (a formula without a cached value is a row
     * error; text starting with = + - @ is refused). Opening balances need `as_of`. 202: the preview is ready at once
     * for a small file (else `processing`, then ready). Audited (kind, file name, row count; never a value).
     */
    public function store(HrImportUploadRequest $request, StartHrImport $action): JsonResponse
    {
        $import = $action->handle($this->user($request), $request->kind(), $request->workbook(), $request->asOf());

        return (new HrImportResource($import->load('rows')))->response()->setStatusCode(202);
    }

    /**
     * Show an HR import and its preview.
     *
     * The uploader only, while holding `hr_imports.manage`; anyone else, an unknown or a pruned import → 404. Rows:
     * ok | error | needs_choice (a conflict with existing data: choose skip, or update for an existing employee number)
     * | skipped. The preview expires 30 minutes after it is ready.
     */
    public function show(Request $request, string $import, HrImportAccess $access): HrImportResource
    {
        return new HrImportResource($access->forUploader($this->user($request), $import)->load('rows'));
    }

    /**
     * Save the uploader's choices.
     *
     * `{choices: [{row, action: skip | update}]}`: skip any row; update only a row naming an existing employee (it
     * updates that employee with the file's values). 404 / 409 as the confirm. Returns the rebuilt preview.
     */
    public function choices(HrImportChoicesRequest $request, string $import, HrImportAccess $access, SaveHrImportChoices $action): HrImportResource
    {
        $model = $access->forUploader($this->user($request), $import);

        return new HrImportResource($action->handle($model, $request->choices())->load('rows'));
    }

    /**
     * Confirm (apply) an HR import.
     *
     * ALL OR NOTHING: every row is re-validated against the current data with the choices; a row in error or still
     * needing a choice → 422 (errors keyed `rows.<n>`) and nothing is written. Otherwise each row goes through the
     * single endpoint's own action (employees: create / update, account, department head; balances; contracts).
     * 409 `import_expired` / `import_not_ready` / `import_already_applied`.
     *
     * `accounts`: each NEW login account's temporary password (must be changed at first sign-in), returned ONCE here:
     * never stored, audited or shown again.
     *
     * @response array{data: array{id: string, kind: string, status: string, accounts: list<array{employee_number: string, email: string, temporary_password: string}>}}
     *
     * @throws ValidationException a row in error or still needing a choice (nothing written)
     * @throws HttpResponseException 409: expired, not ready or already applied
     */
    public function confirm(Request $request, string $import, HrImportAccess $access, ApplyHrImport $action): JsonResponse
    {
        $result = $action->handle($access->forUploader($this->user($request), $import), $this->user($request));

        return response()->json(['data' => [
            'id' => $result['import']->id,
            'kind' => $result['import']->kind->value,
            'status' => $result['import']->status->value,
            'accounts' => $result['accounts'],
        ]])->header('Cache-Control', 'no-store');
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
