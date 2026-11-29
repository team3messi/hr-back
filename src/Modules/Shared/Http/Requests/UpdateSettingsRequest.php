<?php

declare(strict_types=1);

namespace Modules\Shared\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Shared\Services\PrintLayout;

/**
 * Per-key authorization (decision T6): weekend_days needs settings.manage; the attendance settings need
 * attendance.manage (HR) or settings.manage. A body containing any key the user may not change → 403.
 */
final class UpdateSettingsRequest extends FormRequest
{
    /** Keys and the permissions that may change them (any of). */
    public const array KEY_PERMISSIONS = [
        'weekend_days' => [Permission::SettingsManage],
        'attendance_grace_minutes' => [Permission::SettingsManage, Permission::AttendanceManage],
        'attendance_lateness_warning_minutes' => [Permission::SettingsManage, Permission::AttendanceManage],
        'attendance_correction_window_working_days' => [Permission::SettingsManage, Permission::AttendanceManage],
        'attendance_overtime_threshold_minutes' => [Permission::SettingsManage, Permission::AttendanceManage],
        'performance_deadline_working_days' => [Permission::SettingsManage, Permission::PerformanceManage],
        'performance_alert_time' => [Permission::SettingsManage, Permission::PerformanceManage],
        'performance_reminder_time' => [Permission::SettingsManage, Permission::PerformanceManage],
        'performance_escalation_time' => [Permission::SettingsManage, Permission::PerformanceManage],
        'performance_comment_window_working_days' => [Permission::SettingsManage, Permission::PerformanceManage],
        'performance_acknowledgment_reminder_working_days' => [Permission::SettingsManage, Permission::PerformanceManage],
        'circular_reminder_interval_working_days' => [Permission::SettingsManage, Permission::CircularsPublishOrg],
        'contract_renewal_inform_working_days' => [Permission::SettingsManage, Permission::ContractRenewalsManage],
        'clearance_reminder_working_days' => [Permission::SettingsManage, Permission::ClearanceManage],
        // HR (clearance.manage is HR-only) or the system admin, as the owner decided.
        'store_import_max_mb' => [Permission::SettingsManage, Permission::ClearanceManage],
        'store_import_max_rows' => [Permission::SettingsManage, Permission::ClearanceManage],
        // The shared print layout: the system admin or HR.
        'print_organization_name' => [Permission::SettingsManage, Permission::ClearanceManage],
        'print_header_text' => [Permission::SettingsManage, Permission::ClearanceManage],
        'print_footer_text' => [Permission::SettingsManage, Permission::ClearanceManage],
        'print_signer_name' => [Permission::SettingsManage, Permission::ClearanceManage],
        'print_signer_title' => [Permission::SettingsManage, Permission::ClearanceManage],
        'print_show_page_numbers' => [Permission::SettingsManage, Permission::ClearanceManage],
        'print_font_size' => [Permission::SettingsManage, Permission::ClearanceManage],
        'print_font_family' => [Permission::SettingsManage, Permission::ClearanceManage],
        'print_logo' => [Permission::SettingsManage, Permission::ClearanceManage],
    ];

    /** Text settings of the print layout and their maximum length. */
    private const array PRINT_TEXTS = [
        'print_organization_name' => 120,
        'print_header_text' => 200,
        'print_footer_text' => 200,
        'print_signer_name' => 100,
        'print_signer_title' => 100,
    ];

    /** The largest logo, decoded (the data URI is stored in the settings). */
    public const int MAX_LOGO_BYTES = 300 * 1024;

    /** Time-of-day settings (HH:MM, 24h). */
    private const array TIME_KEYS = ['performance_alert_time', 'performance_reminder_time', 'performance_escalation_time'];

    /**
     * Complaint settings: hard-coded to ROLES, not permissions (A23), so a system admin can't appoint itself as
     * the escalation director. The director: only an active CEO or Deputy CEO (G-02 / H-14); the overdue days: the hr role.
     */
    public const array ADMINISTRATION_ONLY_KEYS = ['complaints_escalation_user_id', 'complaints_overdue_working_days'];

    /** Integer settings with their allowed range. */
    private const array INTEGER_RANGES = [
        'attendance_grace_minutes' => [0, 60],
        'attendance_lateness_warning_minutes' => [1, 1440],
        'attendance_correction_window_working_days' => [1, 30],
        'attendance_overtime_threshold_minutes' => [0, 240],
        'complaints_overdue_working_days' => [1, 60],
        'performance_deadline_working_days' => [1, 10],
        'performance_comment_window_working_days' => [1, 30],
        'performance_acknowledgment_reminder_working_days' => [1, 30],
        'circular_reminder_interval_working_days' => [1, 30],
        'contract_renewal_inform_working_days' => [1, 30],
        'clearance_reminder_working_days' => [1, 30],
        'store_import_max_mb' => [1, 50],
        'store_import_max_rows' => [100, 100000],
        'print_font_size' => [10, 16],
    ];

    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null) {
            return false;
        }

        // G-02 / H-14: the HR director (complaint escalation target) is set only by an active CEO or Deputy CEO.
        if (array_key_exists('complaints_escalation_user_id', $this->all())
            && ! ($user->is_active && $user->hasRole([Role::Ceo->value, Role::DeputyCeo->value]))) {
            return false;
        }

        if (array_key_exists('complaints_overdue_working_days', $this->all()) && ! $user->hasRole(Role::Hr->value)) {
            return false;
        }

        $keys = array_keys(array_intersect_key(self::KEY_PERMISSIONS, $this->all()));
        $complaintKeysOnly = $keys === [] && array_intersect(self::ADMINISTRATION_ONLY_KEYS, array_keys($this->all())) !== [];

        if ($complaintKeysOnly) {
            return true;
        }

        // An empty body needs one of the permissions; every key sent needs one of its own permissions.
        $checks = $keys === [] ? [[Permission::SettingsManage, Permission::AttendanceManage]] : array_map(fn (string $key): array => self::KEY_PERMISSIONS[$key], $keys);

        foreach ($checks as $permissions) {
            $allowed = array_filter($permissions, fn (Permission $permission): bool => $user->can($permission->value));

            if ($allowed === []) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            /**
             * Weekend days as day numbers (0 = Sunday … 5 = Friday, 6 = Saturday). Unique;
             * at least one working day must remain (max 6 entries). `settings.manage` only.
             */
            'weekend_days' => ['sometimes', 'array', 'min:1', 'max:6'],
            'weekend_days.*' => ['required', 'integer', 'distinct', 'between:0,6'],
            /** Minutes of grace for check-in and check-out (A4), 0–60. `attendance.manage` or `settings.manage`. */
            'attendance_grace_minutes' => ['sometimes', 'integer', 'between:0,60'],
            /** Monthly late + early-leave minutes that trigger the warning (T3), 1–1440. */
            'attendance_lateness_warning_minutes' => ['sometimes', 'integer', 'between:1,1440'],
            /** Working days to submit a fingerprint correction (A5), 1–30. */
            'attendance_correction_window_working_days' => ['sometimes', 'integer', 'between:1,30'],
            /** Minutes after the shift end before time counts as overtime, 0–240. */
            'attendance_overtime_threshold_minutes' => ['sometimes', 'integer', 'between:0,240'],
            /**
             * The HR director who receives overdue normal / confidential complaints: an ACTIVE user with the HR role and
             * an employee record, never the one setting it; or null. Set only by the CEO or the Deputy CEO (G-02 / H-14);
             * cleared automatically when its holder loses hr.
             */
            'complaints_escalation_user_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('users', 'id')->where('is_active', true),
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $user = is_string($value) ? User::query()->find($value) : null;

                    if ($user instanceof User && (! $user->hasRole(Role::Hr->value) || $user->employee_id === null || $user->is($this->user()))) {
                        $fail(__('identity.complaints_escalation_user_role'));
                    }
                }],
            /** Working days 1–N of the next month to submit evaluations + the department report (M1), 1–10. */
            'performance_deadline_working_days' => ['sometimes', 'integer', 'between:1,10'],
            /** Time of the month-end alert on the last working day (HH:MM, 24h). */
            'performance_alert_time' => ['sometimes', 'string', 'date_format:H:i'],
            /** Time of the daily reminders to incomplete departments (working days, HH:MM). */
            'performance_reminder_time' => ['sometimes', 'string', 'date_format:H:i'],
            /** Time of the escalation to HR on the escalation day (HH:MM). */
            'performance_escalation_time' => ['sometimes', 'string', 'date_format:H:i'],
            /** Working days the employee has to comment on / object to an evaluation (M3), 1–30. */
            'performance_comment_window_working_days' => ['sometimes', 'integer', 'between:1,30'],
            /** Working days after submission before the one acknowledgment reminder (M3), 1–30. */
            'performance_acknowledgment_reminder_working_days' => ['sometimes', 'integer', 'between:1,30'],
            /** Working days between circular acknowledgment reminders, 1–30. `circulars.publish_org` or `settings.manage`. */
            'circular_reminder_interval_working_days' => ['sometimes', 'integer', 'between:1,30'],
            /** Working days HR has to mark a renewal decision as informed (V13), 1–30. `contracts.renewals.manage` or `settings.manage`. */
            'contract_renewal_inform_working_days' => ['sometimes', 'integer', 'between:1,30'],
            /** Working days before an open complaint is overdue, 1–60. The HR role only. */
            'complaints_overdue_working_days' => ['sometimes', 'integer', 'between:1,60'],
            /** Printed documents: the organization name at the top of every page (≤ 120). `settings.manage` or HR. */
            'print_organization_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            /** A line under the name (address, phone; ≤ 200). */
            'print_header_text' => ['sometimes', 'nullable', 'string', 'max:200'],
            /** The line at the bottom of every page (≤ 200). */
            'print_footer_text' => ['sometimes', 'nullable', 'string', 'max:200'],
            /** The signer's name at the end of a document (≤ 100). */
            'print_signer_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            /** The signer's title (≤ 100). */
            'print_signer_title' => ['sometimes', 'nullable', 'string', 'max:100'],
            /** Number the pages ("1 / 2"). */
            'print_show_page_numbers' => ['sometimes', 'boolean'],
            /** Body font size in points, 10–16. */
            'print_font_size' => ['sometimes', 'integer', 'between:10,16'],
            /** Body font: tajawal | dejavusans | dejavuserif | freeserif | freesans. */
            'print_font_family' => ['sometimes', 'string', Rule::in(PrintLayout::FONTS)],
            /** The logo as a data URI (`data:image/png;base64,…` or jpeg, at most 300 KB decoded); null removes it. */
            'print_logo' => ['sometimes', 'nullable', 'string', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! is_string($value) || ! preg_match('#^data:image/(png|jpeg);base64,([A-Za-z0-9+/=]+)$#', $value, $m)) {
                    $fail(__('settings.print_logo_invalid'));

                    return;
                }

                $bytes = base64_decode($m[2], true);
                $info = $bytes === false ? false : @getimagesizefromstring($bytes);

                if ($bytes === false || $info === false || ! in_array($info['mime'], ['image/png', 'image/jpeg'], true) || strlen($bytes) > self::MAX_LOGO_BYTES) {
                    $fail(__('settings.print_logo_invalid'));
                }
            }],
        ];
    }

    /** @return array<string, mixed> */
    public function changes(): array
    {
        $changes = [];

        if ($this->has('weekend_days')) {
            $days = array_map(intval(...), array_filter($this->array('weekend_days'), is_numeric(...)));
            sort($days);
            $changes['weekend_days'] = $days;
        }

        if ($this->exists('complaints_escalation_user_id')) {
            $value = $this->input('complaints_escalation_user_id');
            $changes['complaints_escalation_user_id'] = is_string($value) ? $value : null;
        }

        foreach (self::TIME_KEYS as $key) {
            if ($this->has($key)) {
                $changes[$key] = $this->string($key)->toString();
            }
        }

        foreach (self::PRINT_TEXTS as $key => $max) {
            if ($this->exists($key)) {
                $changes[$key] = trim($this->string($key)->toString());
            }
        }

        if ($this->exists('print_show_page_numbers')) {
            $changes['print_show_page_numbers'] = $this->boolean('print_show_page_numbers');
        }

        if ($this->has('print_font_family')) {
            $changes['print_font_family'] = $this->string('print_font_family')->toString();
        }

        if ($this->exists('print_logo')) {
            $logo = $this->input('print_logo');
            $changes['print_logo'] = is_string($logo) ? $logo : null;
        }

        foreach (array_keys(self::INTEGER_RANGES) as $key) {
            if ($this->has($key)) {
                $changes[$key] = $this->integer($key);
            }
        }

        return $changes;
    }
}
