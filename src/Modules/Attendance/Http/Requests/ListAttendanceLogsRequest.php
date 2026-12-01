<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Identity\Enums\Permission;
use Modules\Shared\Http\Requests\Concerns\HasPagination;

/** Paginated raw punches. Requires `attendance.manage`. */
final class ListAttendanceLogsRequest extends FormRequest
{
    use HasPagination;

    public function authorize(): bool
    {
        return $this->user()?->can(Permission::AttendanceManage->value) ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'employee_id' => ['sometimes', 'nullable', 'uuid'],
            /** Y-m-d, from 00:00 (Asia/Baghdad). */
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            /** Y-m-d, to the end of that day. Not before `from`. */
            'to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            ...$this->paginationRules(),
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'employee_id' => __('attendance_import.attributes.employee_id'),
            'from' => __('attendance_import.attributes.from'),
            'to' => __('attendance_import.attributes.to'),
        ];
    }
}
