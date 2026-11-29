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
    /** @return array{weekend_days: mixed, attendance_grace_minutes: mixed, attendance_lateness_warning_minutes: mixed, attendance_correction_window_working_days: mixed, attendance_overtime_threshold_minutes: mixed, complaints_escalation_user_id: mixed, complaints_overdue_working_days: mixed, performance_deadline_working_days: mixed, performance_alert_time: mixed, performance_reminder_time: mixed, performance_escalation_time: mixed, performance_comment_window_working_days: mixed, performance_acknowledgment_reminder_working_days: mixed, circular_reminder_interval_working_days: mixed, contract_renewal_inform_working_days: mixed, clearance_reminder_working_days: mixed, store_import_max_mb: mixed, store_import_max_rows: mixed, print_organization_name: mixed, print_header_text: mixed, print_footer_text: mixed, print_signer_name: mixed, print_signer_title: mixed, print_show_page_numbers: mixed, print_font_size: mixed, print_font_family: mixed, print_logo: mixed} */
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
             * The HR director who receives overdue normal / confidential complaints (null = none).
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
            /**
             * Working days 1–N of the next month to submit evaluations and the department report.
             *
             * @var int
             */
            'performance_deadline_working_days' => $settings['performance_deadline_working_days'] ?? null,
            /**
             * Time (HH:MM) of the combined month-end alert on the last working day.
             *
             * @var string
             */
            'performance_alert_time' => $settings['performance_alert_time'] ?? null,
            /**
             * Time (HH:MM) of the daily reminders to incomplete departments (working days).
             *
             * @var string
             */
            'performance_reminder_time' => $settings['performance_reminder_time'] ?? null,
            /**
             * Time (HH:MM) of the escalation to HR on the escalation day.
             *
             * @var string
             */
            'performance_escalation_time' => $settings['performance_escalation_time'] ?? null,
            /**
             * Working days the employee has to comment on / object to a submitted evaluation.
             *
             * @var int
             */
            'performance_comment_window_working_days' => $settings['performance_comment_window_working_days'] ?? null,
            /**
             * Working days after an evaluation's submission before the one acknowledgment reminder.
             *
             * @var int
             */
            'performance_acknowledgment_reminder_working_days' => $settings['performance_acknowledgment_reminder_working_days'] ?? null,
            /**
             * Working days between circular acknowledgment reminders.
             *
             * @var int
             */
            'circular_reminder_interval_working_days' => $settings['circular_reminder_interval_working_days'] ?? null,
            /**
             * Working days HR has to mark a contract-renewal decision as informed.
             *
             * @var int
             */
            'contract_renewal_inform_working_days' => $settings['contract_renewal_inform_working_days'] ?? null,
            /**
             * Working days between reminders to HR about an incomplete clearance.
             *
             * @var int
             */
            'clearance_reminder_working_days' => $settings['clearance_reminder_working_days'] ?? null,
            /**
             * Store-workbook import: the largest file in MB.
             *
             * @var int
             */
            'store_import_max_mb' => $settings['store_import_max_mb'] ?? null,
            /**
             * Store-workbook import: the most rows per sheet.
             *
             * @var int
             */
            'store_import_max_rows' => $settings['store_import_max_rows'] ?? null,
            /**
             * Printed documents: the organization name at the top of every page.
             *
             * @var string
             */
            'print_organization_name' => $settings['print_organization_name'] ?? '',
            /**
             * Printed documents: the line under the name (address, phone).
             *
             * @var string
             */
            'print_header_text' => $settings['print_header_text'] ?? '',
            /**
             * Printed documents: the line at the bottom of every page.
             *
             * @var string
             */
            'print_footer_text' => $settings['print_footer_text'] ?? '',
            /**
             * Printed documents: the signer's name.
             *
             * @var string
             */
            'print_signer_name' => $settings['print_signer_name'] ?? '',
            /**
             * Printed documents: the signer's title.
             *
             * @var string
             */
            'print_signer_title' => $settings['print_signer_title'] ?? '',
            /**
             * Printed documents: number the pages.
             *
             * @var bool
             */
            'print_show_page_numbers' => $settings['print_show_page_numbers'] ?? true,
            /**
             * Printed documents: body font size in points (10–16).
             *
             * @var int
             */
            'print_font_size' => $settings['print_font_size'] ?? 13,
            /**
             * Printed documents: the body font (tajawal | dejavusans | dejavuserif | freeserif | freesans).
             *
             * @var string
             */
            'print_font_family' => $settings['print_font_family'] ?? 'tajawal',
            /**
             * Printed documents: the logo as a data URI (png / jpeg), or null.
             *
             * @var string|null
             */
            'print_logo' => $settings['print_logo'] ?? null,
        ];
    }
}
