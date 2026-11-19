<?php

declare(strict_types=1);

namespace Modules\Letters\Actions\Warnings;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Letters\Actions\ArchiveLetterToEmployeeFile;
use Modules\Letters\Contracts\LetterRenderer;
use Modules\Letters\Enums\WarningStatus;
use Modules\Letters\Events\WarningInformed;
use Modules\Letters\Models\Warning;
use Modules\Letters\Services\LetterDocuments;
use Modules\Letters\Services\WarningLetter;

/**
 * G4: HR informs the employee of the decision. An approved warning's PDF is archived into the employee file as a
 * "Warning" document (hidden from managers, #11); a rejected case is closed. The employee is notified either way.
 */
final readonly class InformWarning
{
    public function __construct(
        private LetterRenderer $renderer,
        private ArchiveLetterToEmployeeFile $archive,
        private LetterDocuments $documents,
    ) {}

    public function handle(Warning $warning, User $hr): Warning
    {
        return DB::transaction(function () use ($warning, $hr): Warning {
            $warning = Warning::query()->with('employee')->lockForUpdate()->findOrFail($warning->id);

            if (! in_array($warning->status, [WarningStatus::Approved, WarningStatus::Rejected], true)) {
                throw ValidationException::withMessages(['warning' => __('letters.wrong_status')]);
            }

            if ($hr->employee_id !== null && $hr->employee_id === $warning->employee_id) {
                throw ValidationException::withMessages(['warning' => __('letters.warning_self')]);
            }

            $changes = ['status' => WarningStatus::Informed, 'informed_at' => now(), 'informed_by_user_id' => $hr->id];

            if ($warning->status === WarningStatus::Approved) {
                $letter = WarningLetter::rendered($warning);
                $pdf = $this->renderer->pdf($letter, $warning->number, $warning->decided_at);
                $document = $this->archive->handle($warning->employee, $this->documents->typeId(LetterDocuments::WARNING), "{$letter->title} ({$warning->number})", $pdf, $hr);
                $changes['employee_document_id'] = $document->id;
            }

            $warning->update($changes);
            WarningInformed::dispatch($warning->id);

            return $warning;
        });
    }
}
