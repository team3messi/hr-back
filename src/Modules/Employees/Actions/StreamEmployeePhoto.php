<?php

declare(strict_types=1);

namespace Modules\Employees\Actions;

use Modules\Employees\Models\Employee;
use Modules\Employees\Services\PrivateFiles;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Streams the photo for a valid signed URL (inline, so it works in <img src>).
 */
final readonly class StreamEmployeePhoto
{
    public function __construct(private PrivateFiles $files) {}

    public function handle(Employee $employee): StreamedResponse
    {
        $path = $employee->photo_path;

        if ($path === null || ! $this->files->disk()->exists($path)) {
            throw new NotFoundHttpException(__('employees.no_photo'));
        }

        return $this->files->hardened($this->files->disk()->response($path));
    }
}
