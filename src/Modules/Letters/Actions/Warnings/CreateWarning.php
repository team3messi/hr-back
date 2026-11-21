<?php

declare(strict_types=1);

namespace Modules\Letters\Actions\Warnings;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Letters\Enums\WarningSource;
use Modules\Letters\Enums\WarningStatus;
use Modules\Letters\Events\WarningRecommended;
use Modules\Letters\Models\Warning;
use Modules\Requests\Services\AttachmentStore;

/**
 * G4 #9: a case starts from a manager's documented recommendation (any employee of their subtree; HR is notified)
 * or from HR directly (recorded at once: the employee is notified and the response window opens). Evidence files are
 * stored with purpose `evidence` (HR / the Deputy CEO only). A manager can never issue a warning.
 */
final readonly class CreateWarning
{
    public function __construct(
        private AttachmentStore $attachments,
        private RecordWarning $record,
    ) {}

    /** @param  list<UploadedFile>  $evidence */
    public function handle(User $actor, string $employeeId, string $incidentDate, string $description, array $evidence): Warning
    {
        $employee = Employee::query()->findOrFail($employeeId);

        if ($actor->employee_id === $employee->id) {
            throw ValidationException::withMessages(['employee_id' => __('letters.warning_self')]);
        }

        $byHr = $actor->can(Permission::WarningsManage->value);
        $manager = $actor->employee;

        if (! $byHr && ! ($manager instanceof Employee && $manager->isManagerOf($employee))) {
            throw new AuthorizationException(__('letters.not_your_employee'));
        }

        return DB::transaction(function () use ($actor, $employee, $incidentDate, $description, $evidence, $byHr): Warning {
            $warning = Warning::query()->create([
                'employee_id' => $employee->id,
                'source' => $byHr ? WarningSource::Hr : WarningSource::Manager,
                'recommended_by_employee_id' => $byHr ? null : $actor->employee_id,
                'created_by_user_id' => $actor->id,
                'incident_date' => $incidentDate,
                'description' => $description,
                'status' => WarningStatus::Recommended,
            ]);

            foreach ($evidence as $file) {
                $this->attachments->store($warning, $file, $actor)->forceFill(['purpose' => 'evidence'])->save();
            }

            if ($byHr) {
                return $this->record->handle($warning, $actor);
            }

            WarningRecommended::dispatch($warning->id);

            return $warning;
        });
    }
}
