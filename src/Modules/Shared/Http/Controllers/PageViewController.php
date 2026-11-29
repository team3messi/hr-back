<?php

declare(strict_types=1);

namespace Modules\Shared\Http\Controllers;

use Illuminate\Http\Response;
use Modules\Shared\Actions\RecordPageView;
use Modules\Shared\Http\Requests\RecordPageViewRequest;

/**
 * @tags Audit log
 */
final class PageViewController
{
    /**
     * Record a page view.
     *
     * The app reports each page the signed-in user opens; the audit log shows it as `page_viewed` with the page's
     * `path` (no query string). Pages about complaints keep only their area. Any signed-in account; 240 a minute.
     *
     * @status 204
     */
    public function store(RecordPageViewRequest $request, RecordPageView $action): Response
    {
        $action->handle($request->path());

        return response()->noContent();
    }
}
