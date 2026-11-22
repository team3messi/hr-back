<?php

declare(strict_types=1);

namespace Modules\Employees\Actions;

use Modules\Employees\Models\Employee;
use Modules\Employees\Services\PrivateFiles;
use Modules\Identity\Models\User;
use Modules\Shared\Http\Middleware\EnsureSignedRequesterUsable;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A short-lived signed URL for the employee's photo (usable directly in <img src>).
 */
final readonly class CreateEmployeePhotoUrl
{
    public function __construct(private PrivateFiles $files) {}

    /** @return array{url: string, expires_at: string} */
    public function handle(Employee $employee, User $requester): array
    {
        if ($employee->photo_path === null) {
            throw new NotFoundHttpException(__('employees.no_photo'));
        }

        // The signer is re-checked at download (Phase 9).
        return $this->files->temporaryUrl('employees.photo.download', ['employee' => $employee->id, 'by' => $requester->id, EnsureSignedRequesterUsable::STAMP_PARAMETER => EnsureSignedRequesterUsable::passwordStamp($requester)]);
    }
}
