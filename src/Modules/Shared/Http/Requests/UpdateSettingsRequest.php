<?php

declare(strict_types=1);

namespace Modules\Shared\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Identity\Enums\Permission;

/**
 * Per-key authorization (owner decision, T6): weekend_days needs settings.manage; the attendance settings need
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
    ];

    /** Integer settings with their allowed range. */
    private const array INTEGER_RANGES = [
        'attendance_grace_minutes' => [0, 60],
        'attendance_lateness_warning_minutes' => [1, 1440],
        'attendance_correction_window_working_days' => [1, 30],
        'attendance_overtime_threshold_minutes' => [0, 240],
    ];

    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null) {
            return false;
        }

        $keys = array_keys(array_intersect_key(self::KEY_PERMISSIONS, $this->all()));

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

    /** @return array<string, list<string>> */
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

        foreach (array_keys(self::INTEGER_RANGES) as $key) {
            if ($this->has($key)) {
                $changes[$key] = $this->integer($key);
            }
        }

        return $changes;
    }
}
