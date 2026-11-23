<?php

declare(strict_types=1);

namespace Modules\Store\Http\Controllers;

use Modules\Store\Http\Requests\StoreImportTemplateRequest;
use Modules\Store\Services\Import\ImportTemplate;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * @tags Store: imports
 */
final class StoreImportTemplateController
{
    /**
     * Download a blank import workbook.
     *
     * Same rights as the upload: `store.import`; `template=rooms` also `inventory.manage` (HR). `store` (default): the
     * two sheets "رصيد المواد" and "حركة التسليم" with every column (the optional ones included); `rooms`: one sheet laid
     * out like the room inventory form (copy it once per room). An .xlsx, not stored, `Cache-Control: no-store`.
     *
     * @response 200 string
     */
    public function __invoke(StoreImportTemplateRequest $request, ImportTemplate $templates): BinaryFileResponse
    {
        $path = tempnam(sys_get_temp_dir(), 'tpl').'.xlsx';
        $name = $templates->write($request->template(), $path);

        return response()->download($path, $name, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ])->deleteFileAfterSend();
    }
}
