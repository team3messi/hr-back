<?php

declare(strict_types=1);

namespace Modules\Employees\Actions;

use Modules\Employees\Models\Employee;
use Modules\Employees\Services\PrivateFiles;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A short-lived signed URL for the employee's photo (usable directly in <img src>).
 */
final readonly class CreateEmployeePhotoUrl
{
    public function __construct(private PrivateFiles $files) {}

    /** @return array{url: string, expires_at: string} */
    public function handle(Employee $employee): array
    {
        if ($employee->photo_path === null) {
            throw new NotFoundHttpException(__('employees.no_photo'));
        }

        return $this->files->temporaryUrl('employees.photo.download', ['employee' => $employee->id]);
    }
}
