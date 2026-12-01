<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Shared\Services\OwnRecordGuard;

/** Link / re-link / unlink a fingerprint ID. Requires `attendance.manage`; never to one's OWN record (G-10 / H-04). */
final class RelinkFingerprintRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $employeeId = $this->input('employee_id');

        if (! $user instanceof User || ! $user->can(Permission::AttendanceManage->value)) {
            return false;
        }

        if (is_string($employeeId) && OwnRecordGuard::isOwn($user, $employeeId)) {
            OwnRecordGuard::markDenied();

            return false;
        }

        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** The employee to link (an existing, not deleted one), or null to unlink. */
            'employee_id' => ['present', 'nullable', 'uuid', Rule::exists('employees', 'id')->withoutTrashed()],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['employee_id' => __('attendance_import.attributes.employee_id')];
    }

    public function employeeId(): ?string
    {
        $id = $this->input('employee_id');

        return is_string($id) ? $id : null;
    }
}
