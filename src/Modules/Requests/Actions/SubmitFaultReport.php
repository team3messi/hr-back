<?php

declare(strict_types=1);

namespace Modules\Requests\Actions;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Requests\Enums\FaultStatus;
use Modules\Requests\Events\FaultReportSubmitted;
use Modules\Requests\Models\FaultReport;
use Modules\Requests\Services\AttachmentStore;
use Throwable;

/**
 * Records a fault report for the reporter's own employee record (D10): no approval chain, straight to
 * Administration. The reporter's current department is recorded (E11: its managers can follow it).
 * Optional photo (one, JPG/PNG), removed again if the transaction fails. Administration is notified after commit.
 */
final readonly class SubmitFaultReport
{
    public function __construct(private AttachmentStore $attachments) {}

    /** @param  array{item_text: string, location: string|null, description: string}  $data */
    public function handle(User $reporter, Employee $employee, array $data, ?UploadedFile $photo): FaultReport
    {
        $storedPath = null;

        try {
            $report = $this->record($reporter, $employee, $data, $photo, $storedPath);
        } catch (Throwable $e) {
            if ($storedPath !== null) {
                Storage::disk(AttachmentStore::DISK)->delete($storedPath);
            }

            throw $e;
        }

        return $report->load(['reporter', 'department', 'attachments', 'statusChanges.changedBy']);
    }

    /** @param  array{item_text: string, location: string|null, description: string}  $data */
    private function record(User $reporter, Employee $employee, array $data, ?UploadedFile $photo, ?string &$storedPath): FaultReport
    {
        return DB::transaction(function () use ($reporter, $employee, $data, $photo, &$storedPath): FaultReport {
            $report = FaultReport::query()->create([
                ...$data,
                'reporter_employee_id' => $employee->id,
                'reported_by_user_id' => $reporter->id,
                'department_id' => $employee->department_id,
                'status' => FaultStatus::Open,
            ]);

            $report->statusChanges()->create([
                'from_status' => null,
                'to_status' => FaultStatus::Open,
                'changed_by_user_id' => $reporter->id,
                'occurred_at' => now(),
            ]);

            if ($photo instanceof UploadedFile) {
                $storedPath = $this->attachments->store($report, $photo, $reporter)->file_path;
            }

            FaultReportSubmitted::dispatch($report->id);

            return $report;
        });
    }
}
