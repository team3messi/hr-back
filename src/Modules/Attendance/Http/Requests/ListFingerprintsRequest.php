<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Identity\Enums\Permission;

/** Fingerprint IDs with their punch totals and linked employee. Requires `attendance.manage`. */
final class ListFingerprintsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permission::AttendanceManage->value) ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** 1 = only IDs no employee holds, 0 = only linked ones. Omit for all. */
            'unmapped' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['unmapped' => __('attendance_import.attributes.unmapped')];
    }

    /** null = no filter. */
    public function unmapped(): ?bool
    {
        return $this->has('unmapped') ? $this->boolean('unmapped') : null;
    }
}
