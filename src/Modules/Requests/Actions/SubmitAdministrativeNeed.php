<?php

declare(strict_types=1);

namespace Modules\Requests\Actions;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Requests\Enums\AdministrativeNeedStatus;
use Modules\Requests\Models\AdministrativeNeed;
use Modules\Requests\Services\AttachmentStore;
use Modules\Workflow\Services\ApprovalEngine;
use Throwable;

/**
 * Submits an administrative need into its approval chain (D10). $submitter is the real submitter: the
 * employee themselves, or a manager with rights over them (D4: the engine then skips the manager step).
 * Optional attachment (not restricted). Not for a terminated employee (422). Everything is rolled back, and the stored file removed, when the
 * engine refuses the submission (e.g. no eligible approver, E2).
 */
final readonly class SubmitAdministrativeNeed
{
    public function __construct(
        private ApprovalEngine $engine,
        private AttachmentStore $attachments,
    ) {}

    public function handle(User $submitter, Employee $employee, string $title, string $description, ?UploadedFile $file): AdministrativeNeed
    {
        if (! $employee->isActive()) {
            throw ValidationException::withMessages(['request' => __('requests.employee_terminated')]);
        }

        $storedPath = null;

        try {
            $need = DB::transaction(function () use ($submitter, $employee, $title, $description, $file, &$storedPath): AdministrativeNeed {
                $need = AdministrativeNeed::query()->create([
                    'employee_id' => $employee->id,
                    'title' => $title,
                    'description' => $description,
                    'status' => AdministrativeNeedStatus::Pending,
                    'submitted_by_user_id' => $submitter->id,
                ]);

                if ($file instanceof UploadedFile) {
                    $storedPath = $this->attachments->store($need, $file, $submitter)->file_path;
                }

                $this->engine->submit($need, $submitter);

                return $need;
            });
        } catch (Throwable $e) {
            if ($storedPath !== null) {
                Storage::disk(AttachmentStore::DISK)->delete($storedPath);
            }

            throw $e;
        }

        return $need->refresh()->load(ShowAdministrativeNeed::RELATIONS);
    }
}
