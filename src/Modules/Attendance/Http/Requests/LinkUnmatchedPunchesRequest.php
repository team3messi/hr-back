<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Attendance\Services\Import\AttendanceFileParser;
use Modules\Identity\Enums\Permission;

/** Link a fingerprint ID to an employee (T8). Requires `attendance.manage`. */
final class LinkUnmatchedPunchesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permission::AttendanceManage->value) ?? false;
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
