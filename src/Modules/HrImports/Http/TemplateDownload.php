<?php

declare(strict_types=1);

namespace Modules\HrImports\Http;

use Illuminate\Http\ResponseTrait;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * A file download that is also a Laravel response (status(), header(), …), so middleware and test helpers that treat
 * every response as Laravel's work on it; still streamed from the file and deleted after sending.
 */
final class TemplateDownload extends BinaryFileResponse
{
    use ResponseTrait;
}
