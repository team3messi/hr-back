<?php

declare(strict_types=1);

namespace Modules\Shared\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * All system settings (stored values, or defaults when never changed).
 *
 * @property array<string, mixed> $resource
 */
final class SettingsResource extends JsonResource
{
    /** @return array{weekend_days: mixed, attendance_grace_minutes: mixed, attendance_lateness_warning_minutes: mixed, attendance_correction_window_working_days: mixed, attendance_overtime_threshold_minutes: mixed, complaints_escalation_user_id: mixed, complaints_overdue_working_days: mixed} */
    public function toArray(Request $request): array
    {
        $settings = $this->resource;

        return [
            /**
             * Weekend days (0 = Sunday … 5 = Friday, 6 = Saturday).
             *
             * @var list<int>
             */
            'weekend_days' => $settings['weekend_days'] ?? null,
            /**
             * Grace minutes for check-in and check-out (A4).
             *
             * @var int
             */
            'attendance_grace_minutes' => $settings['attendance_grace_minutes'] ?? null,
            /**
             * Monthly late + early-leave minutes that trigger the warning to the manager and HR (T3).
             *
             * @var int
             */
            'attendance_lateness_warning_minutes' => $settings['attendance_lateness_warning_minutes'] ?? null,
            /**
             * Working days an employee has to submit a fingerprint correction (A5).
             *
             * @var int
             */
            'attendance_correction_window_working_days' => $settings['attendance_correction_window_working_days'] ?? null,
            /**
             * Minutes worked after the shift end before they count as overtime.
             *
             * @var int
             */
            'attendance_overtime_threshold_minutes' => $settings['attendance_overtime_threshold_minutes'] ?? null,
            /**
             * The Administration & HR director who receives overdue normal / confidential complaints (null = none).
             *
             * @var string|null
             */
            'complaints_escalation_user_id' => $settings['complaints_escalation_user_id'] ?? null,
            /**
             * Working days before an open complaint is overdue.
             *
             * @var int
             */
            'complaints_overdue_working_days' => $settings['complaints_overdue_working_days'] ?? null,
        ];
    }
}
