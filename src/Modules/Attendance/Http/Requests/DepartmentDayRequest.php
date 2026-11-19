<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Modules\Attendance\Policies\AttendanceViewPolicy;
use Modules\Organization\Models\Department;

/** One day for a department subtree. Unknown or malformed department ids answer 403 (authorized first). */
final class DepartmentDayRequest extends FormRequest
{
    public function authorize(): bool
    {
        $department = $this->department();

        return $department instanceof Department && Gate::allows(AttendanceViewPolicy::VIEW_DEPARTMENT, [$department]);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'department_id' => ['required', 'uuid'],
            /** Y-m-d, default today. */
            'date' => ['sometimes', 'date_format:Y-m-d'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    public function department(): ?Department
    {
        $id = $this->query('department_id');

        return is_string($id) && Str::isUuid($id) ? Department::query()->find($id) : null;
    }

    public function day(): CarbonImmutable
    {
        return $this->has('date') ? CarbonImmutable::parse($this->string('date')->toString()) : CarbonImmutable::today();
    }

    public function perPage(): int
    {
        return $this->integer('per_page', 50);
    }
}
