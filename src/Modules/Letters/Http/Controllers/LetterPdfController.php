<?php

declare(strict_types=1);

namespace Modules\Letters\Http\Controllers;

use Illuminate\Http\Request;
use Modules\Letters\Actions\StreamLetterPdf;
use Symfony\Component\HttpFoundation\Response;

/**
 * @tags Letters
 */
final class LetterPdfController
{
    /**
     * Download a letter PDF (signed URL).
     *
     * Only reachable through a pdf-link endpoint. The signed user's access is re-checked.
     *
     * @unauthenticated
     */
    public function file(Request $request, string $type, string $id, StreamLetterPdf $action): Response
    {
        $by = $request->query('by');

        return $action->handle($type, $id, is_string($by) ? $by : null);
    }
}
