<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Attendance\Enums\CorrectionStatus;
use Modules\Attendance\Models\FingerprintCorrection;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Workflow\Services\ApprovalEngine;

/**
 * Submits a fingerprint correction (T7) into its approval chain (manager → HR). $submitter is the real submitter:
 * the employee, or a manager with rights over them (D4: the engine then skips the manager step). One pending or
 * approved correction per employee and date (checked, with the partial unique index as the backstop).
 */
final readonly class SubmitFingerprintCorrection
{
    public function __construct(
        private CheckCorrectionRequest $check,
        private ApprovalEngine $engine,
    ) {}

    public function handle(User $submitter, Employee $employee, CarbonImmutable $date, ?string $in, ?string $out, bool $outNextDay, string $reason): FingerprintCorrection
    {
        $this->check->handle($employee, $date, $in, $out, $outNextDay);

        try {
            $correction = DB::transaction(function () use ($submitter, $employee, $date, $in, $out, $outNextDay, $reason): FingerprintCorrection {
                $exists = FingerprintCorrection::query()
                    ->where('employee_id', $employee->id)
                    ->whereDate('date', $date->toDateString())
                    ->whereIn('status', [CorrectionStatus::Pending, CorrectionStatus::Approved])
                    ->exists();

                if ($exists) {
                    throw ValidationException::withMessages(['date' => __('attendance_corrections.one_per_day')]);
                }

                $correction = FingerprintCorrection::query()->create([
                    'employee_id' => $employee->id,
                    'date' => $date->toDateString(),
                    'requested_in' => $in,
                    'requested_out' => $out,
                    'requested_out_next_day' => $outNextDay,
                    'reason' => $reason,
                    'status' => CorrectionStatus::Pending,
                    'submitted_by_user_id' => $submitter->id,
                ]);

                $this->engine->submit($correction, $submitter);

                return $correction;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['date' => __('attendance_corrections.one_per_day')]);
        }

        return $correction->refresh()->load(ShowFingerprintCorrection::RELATIONS);
    }
}
