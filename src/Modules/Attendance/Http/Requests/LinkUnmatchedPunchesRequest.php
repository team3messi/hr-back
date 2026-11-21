<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Attendance\Services\Import\AttendanceFileParser;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Shared\Services\OwnRecordGuard;

/** Link a fingerprint ID to an employee (T8). Requires `attendance.manage`. */
final class LinkUnmatchedPunchesRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $employeeId = $this->input('employee_id');

        if (! $user instanceof User || ! $user->can(Permission::AttendanceManage->value)) {
            return false;
        }

        // G-10 / H-04: an HR member never links punches to their OWN record.
        return ! (is_string($employeeId) && OwnRecordGuard::isOwn($user, $employeeId));
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** The device user ID shown in the unmatched list. */
            'fingerprint_id' => ['required', 'string', 'max:'.AttendanceFileParser::MAX_FINGERPRINT_LENGTH],
            /** An existing (not deleted) employee. */
            'employee_id' => ['required', 'uuid', Rule::exists('employees', 'id')->withoutTrashed()],
        ];
    }
}
