<?php

declare(strict_types=1);

namespace Modules\Training\Http\Controllers;

use App\Http\Controllers\Controller;
use Dedoc\Scramble\Attributes\Response as ResponseAttribute;
use Illuminate\Http\Request;
use Modules\Identity\Models\User;
use Modules\Training\Services\TrainingCertificateFiles;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The signed certificate file (T2): the requester named in the link must still see the training; 404 otherwise. */
final class TrainingCertificateFileController extends Controller
{
    /**
     * Download a training certificate (signed URL).
     *
     * @throws AccessDeniedHttpException invalid or expired signature
     */
    #[ResponseAttribute(200, 'The certificate (PDF / JPG / PNG)', mediaType: 'application/octet-stream', type: 'string', format: 'binary')]
    public function __invoke(Request $request, string $training, TrainingCertificateFiles $files): StreamedResponse
    {
        $requester = User::query()->find($request->query('by'));

        if (! $requester instanceof User) {
            throw new NotFoundHttpException;
        }

        return $files->stream($training, $requester);
    }
}
