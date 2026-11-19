<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use LogicException;
use Modules\Attendance\Policies\AttendanceViewPolicy;
use Modules\Employees\Models\Employee;

/** HR adds a manual punch (T5, attendance.manage). */
final class StoreManualPunchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows(AttendanceViewPolicy::MANAGE_PUNCHES);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'employee_id' => ['required', 'uuid', Rule::exists('employees', 'id')],
            /** Local time (Asia/Baghdad), "Y-m-d H:i". Not in the future. */
            'punched_at' => ['required', 'date_format:Y-m-d H:i'],
            'reason' => ['required', 'string', 'max:1000'],
        ];
    }

    public function employee(): Employee
    {
        return Employee::query()->withTrashed()->findOrFail($this->string('employee_id')->toString());
    }

    public function punchedAt(): CarbonImmutable
    {
        // "|" resets the unspecified fields (seconds) to zero instead of taking them from the current time.
        return CarbonImmutable::createFromFormat('Y-m-d H:i|', $this->string('punched_at')->toString())
            ?: throw new LogicException('punched_at is validated as Y-m-d H:i.');
    }

    public function reason(): string
    {
        return $this->string('reason')->toString();
    }
}
