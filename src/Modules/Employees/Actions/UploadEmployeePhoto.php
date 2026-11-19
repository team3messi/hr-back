<?php

declare(strict_types=1);

namespace Modules\Employees\Actions;

use Illuminate\Http\UploadedFile;
use Modules\Employees\Models\Employee;
use Modules\Employees\Services\PrivateFiles;
use Throwable;

/**
 * Stores the employee's photo on the private disk, replacing (and deleting) the previous one.
 */
final readonly class UploadEmployeePhoto
{
    public function __construct(private PrivateFiles $files) {}

    public function handle(Employee $employee, UploadedFile $photo): Employee
    {
        $previous = $employee->photo_path;
        $path = $this->files->store($photo, "employees/{$employee->id}/photo");

        try {
            $employee->update(['photo_path' => $path]);
        } catch (Throwable $e) {
            $this->files->delete($path);

            throw $e;
        }

        if ($previous !== null) {
            $this->files->delete($previous);
        }

        return $employee;
    }
}
