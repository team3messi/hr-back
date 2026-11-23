<?php

declare(strict_types=1);

namespace Modules\Training\Actions;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Modules\Training\Enums\TrainingStatus;
use Modules\Training\Models\Training;
use Modules\Training\Services\TrainingNotifier;
use RuntimeException;
use Throwable;

/**
 * POST trainings (T1): an employee submits its own; HR may add one for any employee. Always under review (HR verifies
 * even what HR adds, and never its own: T4). The certificate (content-checked by the request) goes to the private disk.
 * Audited; HR is notified after commit (T8).
 */
final readonly class SubmitTraining
{
    public const string DISK = 'local';

    public function __construct(private AuditLogger $audit, private TrainingNotifier $notifier) {}

    /** @param  array{course_name: string, provider: string, starts_on: string, ends_on: string, hours: string}  $fields */
    public function handle(User $actor, string $employeeId, array $fields, ?UploadedFile $certificate): Training
    {
        $id = Str::uuid7()->toString();
        $path = null;

        if ($certificate !== null) {
            $extension = strtolower((string) $certificate->extension());
            $path = $certificate->storeAs("trainings/{$id}", Str::uuid7()->toString().'.'.$extension, self::DISK);

            if ($path === false) {
                throw new RuntimeException('Could not store the certificate.');
            }
        }

        try {
            $training = DB::transaction(function () use ($id, $actor, $employeeId, $fields, $certificate, $path): Training {
                $training = new Training;
                $training->id = $id;
                $training->fill([
                    ...$fields,
                    'employee_id' => strtolower($employeeId),
                    'status' => TrainingStatus::UnderReview,
                    'certificate_path' => $path,
                    'certificate_original_name' => $certificate?->getClientOriginalName(),
                    'submitted_by_user_id' => $actor->id,
                ])->save();

                $this->audit->record(AuditAction::TrainingSubmitted, $training, new: [
                    'employee_id' => $training->employee_id,
                    'course_name' => $training->course_name,
                    'provider' => $training->provider,
                    'starts_on' => $fields['starts_on'],
                    'ends_on' => $fields['ends_on'],
                    'hours' => $training->hours,
                    'certificate' => $path !== null,
                ], actorUserId: $actor->id);

                DB::afterCommit(fn () => $this->notifier->submitted($training->load('employee'), $actor));

                return $training;
            });
        } catch (Throwable $e) {
            if (is_string($path)) {
                Storage::disk(self::DISK)->delete($path);
            }

            throw $e;
        }

        return $training->load('employee');
    }
}
