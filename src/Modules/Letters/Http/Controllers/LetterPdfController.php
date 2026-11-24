<?php

declare(strict_types=1);

namespace Modules\Letters\Http\Controllers;

use Dedoc\Scramble\Attributes\Response as OpenApiResponse;
use Illuminate\Http\Request;
use Modules\Letters\Actions\StreamLetterPdf;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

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
     *
     * @response \Symfony\Component\HttpFoundation\BinaryFileResponse
     */
    #[OpenApiResponse(200, 'The letter PDF (inline).', mediaType: 'application/pdf', type: 'string', format: 'binary')]
    /**
     * @throws AccessDeniedHttpException
     * @throws NotFoundHttpException
     */
    public function file(Request $request, string $type, string $id, StreamLetterPdf $action): Response
    {
        $by = $request->query('by');

        return $action->handle($type, $id, is_string($by) ? $by : null);
    }
}
